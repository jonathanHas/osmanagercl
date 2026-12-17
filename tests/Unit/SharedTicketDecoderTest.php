<?php

namespace Tests\Unit;

use App\Services\Till\SharedTicketDecoder;
use App\Services\Till\SharedTicketEncoder;
use App\Services\Till\TicketDecodeException;
use App\Services\Till\TillTax;
use App\Services\Till\TillTicketLine;
use PHPUnit\Framework\TestCase;

/**
 * Reading a pinned ticket back.
 *
 * tests/Fixtures/till-pins/till-made-*.bin are tickets pinned at the shop's
 * own tills (uniCenta 3.91.3, December 2022); beside each is what the real
 * classes printed for it (harness/Dump.java). The figures asserted here are
 * taken from those dumps. If the decoder is changed, run it over the fixtures
 * and compare with the dumps again.
 */
class SharedTicketDecoderTest extends TestCase
{
    private static function fixture(string $name): string
    {
        return file_get_contents(dirname(__DIR__).'/Fixtures/till-pins/'.$name);
    }

    /** `total=` as the real classes printed it. */
    private static function dumpedTotal(string $name): float
    {
        preg_match('/^total=(.+)$/m', self::fixture($name), $match);

        return round((float) $match[1], 2);
    }

    public function test_it_reads_a_ticket_pinned_at_a_till(): void
    {
        $ticket = (new SharedTicketDecoder)->decode(self::fixture('till-made-plain.bin'));
        $dump = self::fixture('till-made-plain.dump.txt');

        $this->assertStringContainsString('id='.$ticket->id."\n", $dump);
        $this->assertSame(0, $ticket->type);
        $this->assertSame(1671565984120, $ticket->date->getTimestampMs());
        $this->assertNull($ticket->customer);
        $this->assertSame([], $ticket->properties);
        $this->assertCount(substr_count($dump, "\nline "), $ticket->lines);
        $this->assertSame(self::dumpedTotal('till-made-plain.dump.txt'), $ticket->total());
        $this->assertNull($ticket->pinUuid());

        // Every line as the till's own classes saw it.
        foreach ($ticket->lines as $line) {
            $this->assertStringContainsString(' product='.$line->productId.' ', $dump);
            $this->assertStringContainsString(' name='.$line->name."\n", $dump);
            $this->assertSame($line->name, $line->properties['product.name']);
        }
    }

    public function test_a_ticket_with_a_customer_account_on_it_is_read_too(): void
    {
        $ticket = (new SharedTicketDecoder)->decode(self::fixture('till-made-customer.bin'));

        $this->assertSame('Orders', $ticket->customer);
        $this->assertSame(1671571033911, $ticket->date->getTimestampMs());
        $this->assertCount(14, $ticket->lines);
        $this->assertSame(self::dumpedTotal('till-made-customer.dump.txt'), $ticket->total());
    }

    public function test_it_reads_back_what_the_encoder_writes(): void
    {
        $id = '0f8fad5b-d9cb-469f-a165-70867728950e';
        $standard = new TillTax('002', 'Tax Standard', '002', 0.23, order: 1);

        $content = (new SharedTicketEncoder)->encode($id, 1797336000000, [
            new TillTicketLine('p-1', 0.35, 45.9, new TillTax('000', 'Tax Zero', '000', 0.0), [
                'product.name' => 'Comté 🧀',
                'osm.pin' => $id,
            ]),
            new TillTicketLine(null, 1.0, 0.0, $standard, ['product.name' => 'NOT FOUND 123']),
            new TillTicketLine('p-2', 2.0, 4.0650406504065, $standard, ['product.name' => 'Chutney']),
        ], ['note' => 'x']);

        $ticket = (new SharedTicketDecoder)->decode($content);

        $this->assertSame($id, $ticket->id);
        $this->assertSame(1797336000000, $ticket->date->getTimestampMs());
        $this->assertSame(['note' => 'x'], $ticket->properties);
        $this->assertSame($id, $ticket->pinUuid());
        $this->assertSame(['p-1', null, 'p-2'], array_map(fn ($line) => $line->productId, $ticket->lines));
        $this->assertSame('Comté 🧀', $ticket->lines[0]->name);
        $this->assertSame(0.35, $ticket->lines[0]->multiply);
        $this->assertSame(45.9, $ticket->lines[0]->price);
        $this->assertSame(0.23, $ticket->lines[2]->taxRate);
        $this->assertSame('002', $ticket->lines[2]->taxId);
        $this->assertSame(5.0, round($ticket->lines[2]->unitGross(), 2));
        $this->assertSame(26.06, $ticket->total());    // 16.065 + 0 + 10
    }

    public function test_the_sample_fixture_the_till_classes_read_is_read_the_same(): void
    {
        $ticket = (new SharedTicketDecoder)->decode(self::fixture('sample-ticket.bin'));

        $this->assertSame('0f8fad5b-d9cb-469f-a165-70867728950e', $ticket->id);
        $this->assertSame(self::dumpedTotal('sample-ticket.dump.txt'), $ticket->total());
    }

    public function test_anything_else_is_refused_rather_than_guessed_at(): void
    {
        $good = self::fixture('till-made-plain.bin');
        $decoder = new SharedTicketDecoder;

        foreach ([
            'empty' => '',
            'not java' => 'hello',
            'cut short' => substr($good, 0, 900),
            'trailing bytes' => $good."\x00",
            'a string, not a ticket' => "\xAC\xED\x00\x05\x74\x00\x02hi",
        ] as $case => $content) {
            try {
                $decoder->decode($content);
                $this->fail("Decoded: {$case}");
            } catch (TicketDecodeException) {
                $this->addToAssertionCount(1);
            }
        }

        // The decoder is left usable after a failure.
        $this->assertCount(12, $decoder->decode($good)->lines);
    }
}
