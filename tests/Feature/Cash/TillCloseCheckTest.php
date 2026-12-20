<?php

namespace Tests\Feature\Cash;

use App\Models\CashReconciliation;
use App\Models\Permission;
use App\Models\Role;
use App\Models\TillCloseFix;
use App\Models\User;
use App\Services\Cash\TillCloseCheckService;
use App\Services\Cash\TillCloseFixService;
use App\Services\Cash\TillCountService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsPosTillFixture;
use Tests\TestCase;

/**
 * Till close check: finding closes that went wrong, the fix, its undo, the
 * warning on the till count.
 */
class TillCloseCheckTest extends TestCase
{
    use BuildsPosTillFixture;
    use RefreshDatabase;

    private User $admin;

    private TillCloseCheckService $check;

    private TillCloseFixService $fixes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPos();
        Carbon::setTestNow('2026-11-20 10:00:00');

        $role = Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin']);
        $this->admin = User::factory()->create(['role_id' => $role->id]);
        $this->till('OrgStore');

        $this->check = app(TillCloseCheckService::class);
        $this->fixes = app(TillCloseFixService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function close(string $money, int $seq, string $start, ?string $end, string $host = 'OrgStore'): void
    {
        DB::connection('pos')->table('CLOSEDCASH')->insert([
            'MONEY' => $money, 'HOST' => $host, 'HOSTSEQUENCE' => $seq,
            'DATESTART' => $start, 'DATEEND' => $end, 'NOSALES' => 0,
        ]);
    }

    /** $count cash receipts of €10 on a close, half an hour apart from $first. */
    private function receipts(string $money, string $first, int $count): void
    {
        $time = Carbon::parse($first);
        for ($i = 0; $i < $count; $i++) {
            $id = $money.'-'.$time->format('mdHi');
            DB::connection('pos')->table('RECEIPTS')->insert(['ID' => $id, 'MONEY' => $money, 'DATENEW' => $time->toDateTimeString()]);
            DB::connection('pos')->table('PAYMENTS')->insert(['ID' => $id.'-p', 'RECEIPT' => $id, 'PAYMENT' => 'cash', 'TOTAL' => 10, 'TENDERED' => 10]);
            $time->addMinutes(30);
        }
    }

    private function onClose(string $money): int
    {
        return DB::connection('pos')->table('RECEIPTS')->where('MONEY', $money)->count();
    }

    private function closeRow(string $money): object
    {
        return DB::connection('pos')->table('CLOSEDCASH')->where('MONEY', $money)->first();
    }

    /** Monday and Tuesday on close C; the close opened on Monday evening (S) left open. */
    private function mergedDays(): void
    {
        $this->close('C', 10, '2026-11-07 18:30:00', '2026-11-10 18:40:00');
        $this->close('S', 11, '2026-11-09 18:35:00', null);
        $this->close('N', 12, '2026-11-11 08:00:00', null);
        $this->receipts('C', '2026-11-09 09:00:00', 12);
        $this->receipts('C', '2026-11-09 19:00:00', 1); // after Close Cash on Monday evening
        $this->receipts('C', '2026-11-10 09:00:00', 12);
    }

    public function test_a_normal_run_of_closes_is_not_flagged(): void
    {
        $this->close('A', 1, '2026-11-09 18:30:00', '2026-11-10 18:30:00');
        $this->close('B', 2, '2026-11-10 18:30:00', '2026-11-11 18:30:00');
        $this->close('N', 3, '2026-11-11 18:30:00', null);
        $this->receipts('A', '2026-11-09 18:45:00', 3);  // evening sales after closing
        $this->receipts('A', '2026-11-10 09:00:00', 15);
        $this->receipts('A', '2026-11-10 18:40:00', 2);  // a couple of late ones are ignored
        $this->receipts('B', '2026-11-11 09:00:00', 15);

        $this->assertCount(0, $this->check->problems(fresh: true));
    }

    public function test_two_days_in_one_close_are_found_split_by_time_and_put_back_by_undo(): void
    {
        $this->mergedDays();

        $problem = $this->check->open(fresh: true)->sole();
        $this->assertSame('merged', $problem['kind']);
        $this->assertSame('merged:C', $problem['signature']);
        $this->assertSame(13, $problem['moved']);
        $this->assertTrue($problem['fixable']);

        $fix = $this->fixes->apply('merged:C', $this->admin);

        $this->assertSame(12, $this->onClose('C'));
        $this->assertSame(13, $this->onClose('S'));
        $this->assertSame('2026-11-09 18:35:00', $this->closeRow('C')->DATEEND);
        $this->assertSame('2026-11-10 18:40:00', $this->closeRow('S')->DATEEND);
        $this->assertCount(0, $this->check->open(fresh: true));
        $this->assertSame($this->admin->id, $fix->user_id);

        $this->fixes->undo($fix, $this->admin);

        $this->assertSame(25, $this->onClose('C'));
        $this->assertSame(0, $this->onClose('S'));
        $this->assertSame('2026-11-10 18:40:00', $this->closeRow('C')->DATEEND);
        $this->assertNull($this->closeRow('S')->DATEEND);
        $this->assertNotNull($fix->fresh()->undone_at);
        $this->assertCount(1, $this->check->open(fresh: true));
    }

    public function test_a_till_count_made_after_the_second_close_follows_its_day_and_is_worked_out_again(): void
    {
        $this->mergedDays();
        $counts = app(TillCountService::class);
        $till = $this->till('OrgStore');

        // Counted on Tuesday evening against C, which then held both days (€250 cash).
        $count = $counts->save($counts->session('C'), $till, $this->admin, $this->admin, [
            'cash_50' => 5, 'note_float' => 0, 'coin_float' => null, 'card' => 0, 'money_added' => 0, 'payments' => [], 'note' => '',
        ]);
        $this->assertSame(250.0, (float) $count->pos_cash_total);
        $this->assertSame(0.0, (float) $count->variance);

        $fix = $this->fixes->apply('merged:C', $this->admin);

        $count->refresh();
        $this->assertSame('S', $count->closed_cash_id);
        $this->assertSame(130.0, (float) $count->pos_cash_total);
        $this->assertSame(120.0, (float) $count->variance);

        $this->fixes->undo($fix, $this->admin);

        $count->refresh();
        $this->assertSame('C', $count->closed_cash_id);
        $this->assertSame(250.0, (float) $count->pos_cash_total);
        $this->assertSame(0.0, (float) $count->variance);
    }

    public function test_a_close_reused_a_day_later_gives_the_later_day_to_the_close_left_open(): void
    {
        // Friday on C, closed properly. Saturday on S, closed properly, which opened S2.
        // On Sunday the till sold on C again and its Close Cash ended C a second time.
        $this->close('C', 10, '2026-11-12 18:47:00', '2026-11-15 15:40:00');
        $this->close('S', 11, '2026-11-13 18:50:00', '2026-11-14 18:30:00');
        $this->close('S2', 12, '2026-11-14 18:30:00', null); // the newest close on the till
        $this->receipts('C', '2026-11-13 09:00:00', 12);
        $this->receipts('S', '2026-11-14 09:00:00', 12);
        $this->receipts('C', '2026-11-15 10:00:00', 11);

        // Friday's count, made on Friday evening.
        Carbon::setTestNow('2026-11-13 19:00:00');
        $counts = app(TillCountService::class);
        DB::connection('pos')->table('CLOSEDCASH')->where('MONEY', 'C')->update(['DATEEND' => '2026-11-13 18:50:00']);
        $count = $counts->save($counts->session('C'), $this->till('OrgStore'), $this->admin, $this->admin, [
            'cash_50' => 2, 'cash_20' => 1, 'note_float' => 0, 'coin_float' => null, 'card' => 0, 'money_added' => 0, 'payments' => [], 'note' => '',
        ]);
        DB::connection('pos')->table('CLOSEDCASH')->where('MONEY', 'C')->update(['DATEEND' => '2026-11-15 15:40:00']);
        Carbon::setTestNow('2026-11-20 10:00:00');

        $problem = $this->check->open(fresh: true)->sole();
        $this->assertSame('merged', $problem['kind']);
        $this->assertSame(11, $problem['moved']);

        $this->fixes->apply($problem['signature'], $this->admin);

        $this->assertSame(12, $this->onClose('C'));
        $this->assertSame(12, $this->onClose('S'));
        $this->assertSame(11, $this->onClose('S2'));
        $this->assertSame('2026-11-13 18:50:00', $this->closeRow('C')->DATEEND);
        $this->assertSame('2026-11-14 18:30:00', $this->closeRow('S')->DATEEND);
        $this->assertSame('2026-11-15 15:40:00', $this->closeRow('S2')->DATEEND);
        $this->assertCount(0, $this->check->open(fresh: true));

        // Friday's count stays on Friday's close and is right again.
        $count->refresh();
        $this->assertSame('C', $count->closed_cash_id);
        $this->assertSame(120.0, (float) $count->pos_cash_total);
        $this->assertSame(0.0, (float) $count->variance);
    }

    public function test_sales_written_to_a_finished_close_move_to_the_close_that_was_open(): void
    {
        $this->close('A', 1, '2026-11-09 18:30:00', '2026-11-10 18:30:00');
        $this->close('B', 2, '2026-11-10 18:30:00', '2026-11-11 18:30:00');
        $this->close('N', 3, '2026-11-11 18:30:00', null);
        $this->receipts('A', '2026-11-10 09:00:00', 12);
        $this->receipts('B', '2026-11-11 09:00:00', 12);
        $this->receipts('A', '2026-11-11 10:10:00', 6); // a second till program still on A

        $problem = $this->check->open(fresh: true)->sole();
        $this->assertSame('stale', $problem['kind']);
        $this->assertSame(6, $problem['moved']);

        $this->fixes->apply($problem['signature'], $this->admin);

        $this->assertSame(12, $this->onClose('A'));
        $this->assertSame(18, $this->onClose('B'));
        $this->assertSame('2026-11-10 18:30:00', $this->closeRow('A')->DATEEND);
        $this->assertCount(0, $this->check->open(fresh: true));
    }

    public function test_a_day_where_close_cash_was_not_pressed_is_flagged_without_a_fix_and_can_be_marked_checked(): void
    {
        $this->close('A', 1, '2026-11-09 18:30:00', '2026-11-11 18:30:00');
        $this->close('N', 2, '2026-11-11 18:30:00', null);
        $this->receipts('A', '2026-11-10 09:00:00', 12);
        $this->receipts('A', '2026-11-11 09:00:00', 12);

        $problem = $this->check->open(fresh: true)->sole();
        $this->assertSame('noclose', $problem['kind']);
        $this->assertFalse($problem['fixable']);

        try {
            $this->fixes->apply($problem['signature'], $this->admin);
            $this->fail('A problem with no fix was applied.');
        } catch (\RuntimeException $e) {
            $this->assertSame(24, $this->onClose('A'));
        }

        $checked = $this->fixes->markChecked($problem['signature'], $this->admin);
        $this->assertCount(0, $this->check->open(fresh: true));

        $this->fixes->undo($checked, $this->admin);
        $this->assertCount(1, $this->check->open(fresh: true));
    }

    public function test_a_close_that_starts_after_it_ends_gets_its_times_put_in_order(): void
    {
        $this->close('A', 1, '2026-11-08 18:30:00', '2026-11-09 18:30:00');
        $this->close('B', 2, '2026-11-09 18:30:00', '2026-11-11 18:30:00'); // still spans X
        $this->close('X', 3, '2026-11-10 18:21:00', '2026-11-10 18:20:00');
        $this->close('N', 4, '2026-11-11 18:30:00', null);
        $this->receipts('A', '2026-11-09 09:00:00', 12);
        $this->receipts('X', '2026-11-10 09:00:00', 12);
        $this->receipts('B', '2026-11-11 09:00:00', 12);

        $problem = $this->check->open(fresh: true)->sole();
        $this->assertSame('dates', $problem['kind']);

        $this->fixes->apply($problem['signature'], $this->admin);

        $this->assertSame('2026-11-09 18:30:00', $this->closeRow('X')->DATESTART);
        $this->assertSame('2026-11-10 18:20:00', $this->closeRow('B')->DATESTART);
        $this->assertSame(12, $this->onClose('X'));
        $this->assertCount(0, $this->check->open(fresh: true));
    }

    public function test_an_undo_is_refused_when_a_close_has_changed_since_the_fix(): void
    {
        $this->mergedDays();

        // After the fix, something else changes S's end time.
        $fix = $this->fixes->apply('merged:C', $this->admin);
        DB::connection('pos')->table('CLOSEDCASH')->where('MONEY', 'S')->update(['DATEEND' => '2026-11-12 09:00:00']);

        try {
            $this->fixes->undo($fix, $this->admin);
            $this->fail('An undo went ahead over a close that had changed.');
        } catch (\RuntimeException $e) {
            $this->assertSame(13, $this->onClose('S'));
            $this->assertNull($fix->fresh()->undone_at);
        }
    }

    public function test_the_page_is_for_admins_and_applies_a_fix(): void
    {
        $this->mergedDays();

        $managerRole = Role::firstOrCreate(['name' => 'manager'], ['display_name' => 'Manager']);
        $manager = User::factory()->create(['role_id' => $managerRole->id]);
        $this->actingAs($manager)->get(route('tools.till-close-check'))->assertForbidden();
        $this->actingAs($manager)->post(route('tools.till-close-check.apply'), ['signature' => 'merged:C'])->assertForbidden();

        $this->actingAs($this->admin)->get(route('tools.till-close-check'))
            ->assertOk()
            ->assertSee('Mon 9 Nov and Tue 10 Nov 2026 are in one close')
            ->assertSee('13 receipts timed after');

        $this->actingAs($this->admin)->post(route('tools.till-close-check.apply'), ['signature' => 'merged:C'])
            ->assertRedirect(route('tools.till-close-check'))
            ->assertSessionHas('success');

        $this->assertSame(13, $this->onClose('S'));
        $fix = TillCloseFix::sole();

        $this->actingAs($this->admin)->get(route('tools.till-close-check'))
            ->assertOk()
            ->assertSee('Nothing needs a look')
            ->assertSee('Undo this fix');

        $this->actingAs($this->admin)->post(route('tools.till-close-check.undo', $fix))->assertSessionHas('success');
        $this->assertSame(0, $this->onClose('S'));
    }

    public function test_the_page_shows_every_days_sales_and_closes_on_every_till_name(): void
    {
        $this->close('C', 10, '2026-11-12 18:47:00', '2026-11-15 15:40:00');
        $this->close('S', 11, '2026-11-13 18:50:00', '2026-11-14 18:30:00');
        $this->close('X', 1, '2026-11-14 08:00:00', null, 'Some Other PC'); // not a registered till
        $this->receipts('C', '2026-11-13 09:00:00', 12);
        $this->receipts('S', '2026-11-14 09:00:00', 3);
        $this->receipts('X', '2026-11-14 10:00:00', 4);

        $diagnostics = $this->check->diagnostics(Carbon::parse('2026-11-15'));

        $this->assertSame(['2026-11-13', '2026-11-14'], array_keys($diagnostics['days']));
        $this->assertSame(['OrgStore #11', 'Some Other PC #1'], array_column($diagnostics['days']['2026-11-14'], 'close'));
        $this->assertSame(40.0, $diagnostics['days']['2026-11-14'][1]['takings']);
        $this->assertStringContainsString('Some Other PC #1  X  start 2026-11-14 08:00:00  end NULL', $diagnostics['text']);

        $this->actingAs($this->admin)->get(route('tools.till-close-check', ['until' => '2026-11-15']))
            ->assertOk()
            ->assertSee('Some Other PC #1')
            ->assertSee('What the till recorded, 6 Nov to 15 Nov 2026');
    }

    public function test_the_till_count_warns_while_its_close_is_on_the_list(): void
    {
        $this->mergedDays();

        $role = Role::firstOrCreate(['name' => 'manager'], ['display_name' => 'Manager']);
        foreach (['cash_reconciliation.view', 'cash_reconciliation.create'] as $name) {
            $permission = Permission::firstOrCreate(['name' => $name], ['display_name' => $name, 'module' => 'Cash']);
            $role->permissions()->syncWithoutDetaching($permission->id);
        }
        $manager = User::factory()->create(['role_id' => $role->id]);
        $url = route('cash-reconciliation.index', ['till' => $this->till('OrgStore')->id, 'date' => '2026-11-10']);

        $this->actingAs($manager)->get($url)
            ->assertOk()
            ->assertSee('The till total below covers more than one day.')
            ->assertSee('Mon 9 Nov and Tue 10 Nov 2026 are together in one close')
            ->assertDontSee('Open Till close check');

        $this->fixes->apply('merged:C', $this->admin);

        $this->actingAs($manager)->get($url)
            ->assertOk()
            ->assertDontSee('The till total below covers more than one day.');

        $this->assertSame(0, CashReconciliation::count());
    }
}
