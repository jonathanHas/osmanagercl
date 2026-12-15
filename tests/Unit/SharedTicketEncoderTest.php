<?php

namespace Tests\Unit;

use App\Services\Till\SharedTicketEncoder;
use App\Services\Till\TillTax;
use App\Services\Till\TillTicketLine;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * The pinned-ticket bytes written for uniCenta 3.91.3.
 *
 * tests/Fixtures/till-pins/sample-ticket.bin was read back with the real
 * 3.91.3 classes (harness/Dump.java; what they printed is beside it in
 * sample-ticket.dump.txt). The encoder must go on producing exactly those
 * bytes: if this fails after a change, run the harness again before touching
 * the fixture.
 */
class SharedTicketEncoderTest extends TestCase
{
    private const ID = '0f8fad5b-d9cb-469f-a165-70867728950e';

    /** @return list<TillTicketLine> */
    private static function lines(): array
    {
        return [
            new TillTicketLine('05b88ee4-3e91-466d-8586-54b2645bee18', 0.35, 45.9, new TillTax('000', 'Tax Zero', '000', 0.0), [
                'product.name' => 'Comté JuraFlore €',
                'product.taxcategoryid' => '000',
                'osm.pin' => self::ID,
            ]),
            new TillTicketLine('p-2', 2.0, 4.0650406504065, new TillTax('002', 'Tax Standard', '002', 0.23, order: 1), [
                'product.name' => 'Chutney',
                'product.taxcategoryid' => '002',
            ]),
        ];
    }

    public function test_it_writes_the_bytes_the_real_till_classes_were_checked_against(): void
    {
        $bytes = (new SharedTicketEncoder)->encode(self::ID, 1797336000000, self::lines());

        $this->assertSame(
            bin2hex(file_get_contents(__DIR__.'/../Fixtures/till-pins/sample-ticket.bin')),
            bin2hex($bytes)
        );
    }

    public function test_it_is_a_java_object_stream_holding_a_ticket(): void
    {
        $bytes = (new SharedTicketEncoder)->encode(self::ID, 1797336000000, self::lines());

        $this->assertStringStartsWith("\xAC\xED\x00\x05", $bytes);
        $this->assertStringContainsString('com.openbravo.pos.ticket.TicketInfo', $bytes);
        $this->assertStringContainsString('com.openbravo.pos.ticket.TicketLineInfo', $bytes);
        // Each class is described once, then referred back to.
        $this->assertSame(1, substr_count($bytes, 'com.openbravo.pos.ticket.TaxInfo'."\xDA"));
    }

    public function test_one_encoder_can_write_several_tickets(): void
    {
        $encoder = new SharedTicketEncoder;

        $first = $encoder->encode(self::ID, 1797336000000, self::lines());
        $second = $encoder->encode(self::ID, 1797336000000, self::lines());

        $this->assertSame(bin2hex($first), bin2hex($second));
    }

    public function test_characters_outside_the_basic_plane_are_written_as_java_writes_them(): void
    {
        $line = new TillTicketLine('p', 1.0, 1.0, new TillTax('000', 'Zero', '000', 0.0), ['product.name' => 'Gift 🎁']);

        $bytes = (new SharedTicketEncoder)->encode(self::ID, 0, [$line]);

        // U+1F381 as the surrogate pair D83C DF81, three bytes each; never the 4-byte UTF-8 form.
        $this->assertStringContainsString("Gift \xED\xA0\xBC\xED\xBE\x81", $bytes);
        $this->assertStringNotContainsString("\xF0\x9F\x8E\x81", $bytes);
    }

    public function test_a_ticket_needs_an_id_and_finite_numbers(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new SharedTicketEncoder)->encode(self::ID, 0, [
            new TillTicketLine('p', NAN, 1.0, new TillTax('000', 'Zero', '000', 0.0)),
        ]);
    }
}
