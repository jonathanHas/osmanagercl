<?php

namespace App\Services\Till;

use Carbon\CarbonImmutable;
use stdClass;

/**
 * Reads a pinned ticket (SHAREDTICKETS.CONTENT) back: the reverse of
 * SharedTicketEncoder, for tickets this app sent and for those pinned at a
 * till.
 *
 * The first half is a plain reader of a Java object stream. A stream describes
 * its own classes (names, fields and types), so the reader holds no class
 * table: a till-made ticket with a customer on it (CustomerInfoExt, which the
 * encoder never writes) is read the same way. The second half picks the ticket
 * out of what was read, and that part does know uniCenta 3.91.3: the order
 * TicketInfo.writeExternal() writes its parts in, and the field names of
 * TicketLineInfo, TaxInfo and CustomerInfo.
 *
 * Read only, pure bytes in. Anything it cannot make sense of throws
 * TicketDecodeException; callers show the ticket by its name alone. Checked
 * against the real classes with tests/Fixtures/till-pins/harness (Dump).
 */
final class SharedTicketDecoder
{
    private const STREAM_HEADER = "\xAC\xED\x00\x05";

    private const TC_NULL = 0x70;

    private const TC_REFERENCE = 0x71;

    private const TC_CLASSDESC = 0x72;

    private const TC_OBJECT = 0x73;

    private const TC_STRING = 0x74;

    private const TC_ARRAY = 0x75;

    private const TC_BLOCKDATA = 0x77;

    private const TC_ENDBLOCKDATA = 0x78;

    private const TC_BLOCKDATALONG = 0x7A;

    private const TC_LONGSTRING = 0x7C;

    private const BASE_HANDLE = 0x7E0000;

    private const SC_WRITE_METHOD = 0x01;

    private const SC_SERIALIZABLE = 0x02;

    private const SC_EXTERNALIZABLE = 0x04;

    private const SC_BLOCK_DATA = 0x08;

    /** Bytes each primitive field type takes, and how to unpack it. */
    private const PRIMITIVES = [
        'B' => [1, 'c'],
        'C' => [2, 'n'],
        'D' => [8, 'E'],
        'F' => [4, 'G'],
        'I' => [4, 'N'],
        'J' => [8, 'J'],
        'S' => [2, 'n'],
        'Z' => [1, 'C'],
    ];

    /** A ticket is a few kilobytes; nothing sane nests this deep. */
    private const MAX_DEPTH = 64;

    private string $in = '';

    private int $at = 0;

    private int $depth = 0;

    /** @var array<int, mixed> handle => what it stands for */
    private array $handles = [];

    public function decode(string $content): DecodedTicket
    {
        $this->in = $content;
        $this->at = 0;
        $this->depth = 0;
        $this->handles = [];

        try {
            if ($this->take(4) !== self::STREAM_HEADER) {
                throw new TicketDecodeException('Not a Java object stream.');
            }

            $ticket = $this->value();

            if ($this->at !== strlen($this->in)) {
                throw new TicketDecodeException('Bytes left over after the ticket.');
            }

            return $this->ticket($ticket);
        } finally {
            $this->in = '';
            $this->handles = [];
        }
    }

    // ------------------------------------------------------------------
    // The ticket, out of what the stream held
    // ------------------------------------------------------------------

    private function ticket(mixed $object): DecodedTicket
    {
        if (! $object instanceof stdClass || ! str_ends_with($object->class, '.TicketInfo')) {
            throw new TicketDecodeException('The stream does not hold a ticket.');
        }

        // TicketInfo.writeExternal(): id, type, number, customer, date,
        // attributes, lines. The two ints travel as block data.
        $parts = $object->data[$object->class] ?? [];
        $objects = array_values(array_filter($parts, fn ($part) => ! $part instanceof JavaBlock));
        $block = implode('', array_map(fn (JavaBlock $part) => $part->bytes, array_filter($parts, fn ($part) => $part instanceof JavaBlock)));

        if (count($objects) !== 5 || strlen($block) !== 8) {
            throw new TicketDecodeException('The ticket is not laid out as uniCenta 3.91.3 writes it.');
        }

        [$id, $customer, $date, $properties, $lines] = $objects;
        [, $type, $number] = unpack('N2', $block);

        if (! is_string($id) || ! $lines instanceof stdClass) {
            throw new TicketDecodeException('The ticket has no id or no lines.');
        }

        $decoded = [];

        foreach ($this->listItems($lines) as $line) {
            $decoded[] = $this->line($line);
        }

        return new DecodedTicket(
            id: $id,
            type: self::signed32($type),
            number: self::signed32($number),
            date: $this->date($date),
            customer: $customer instanceof stdClass ? self::text($customer->fields['name'] ?? null) : null,
            properties: $properties instanceof stdClass ? $this->properties($properties) : [],
            lines: $decoded,
        );
    }

    private function line(mixed $line): DecodedTicketLine
    {
        if (! $line instanceof stdClass || ! array_key_exists('multiply', $line->fields) || ! array_key_exists('price', $line->fields)) {
            throw new TicketDecodeException('A ticket line is not laid out as uniCenta 3.91.3 writes it.');
        }

        $tax = $line->fields['tax'] ?? null;
        $properties = ($line->fields['attributes'] ?? null) instanceof stdClass
            ? $this->properties($line->fields['attributes'])
            : [];

        return new DecodedTicketLine(
            productId: self::text($line->fields['productid'] ?? null),
            name: $properties['product.name'] ?? '',
            multiply: (float) $line->fields['multiply'],
            price: (float) $line->fields['price'],
            taxId: $tax instanceof stdClass ? self::text($tax->fields['id'] ?? null) : null,
            taxRate: $tax instanceof stdClass ? (float) ($tax->fields['rate'] ?? 0.0) : 0.0,
            properties: $properties,
        );
    }

    /** java.util.Date: its writeObject() writes the time as one long. */
    private function date(mixed $date): ?CarbonImmutable
    {
        if (! $date instanceof stdClass) {
            return null;
        }

        $block = $this->blockOf($date, 'java.util.Date');

        if (strlen($block) !== 8) {
            throw new TicketDecodeException('The ticket date cannot be read.');
        }

        return CarbonImmutable::createFromTimestampMs(unpack('J', $block)[1], date_default_timezone_get());
    }

    /**
     * java.util.Properties: Hashtable.writeObject() writes capacity and count
     * as block data, then each key and value.
     *
     * @return array<string, string>
     */
    private function properties(stdClass $properties): array
    {
        $pairs = array_values(array_filter(
            $properties->data['java.util.Hashtable'] ?? [],
            fn ($part) => ! $part instanceof JavaBlock,
        ));

        if (count($pairs) % 2 !== 0) {
            throw new TicketDecodeException('A set of ticket properties is cut short.');
        }

        $out = [];

        for ($i = 0; $i < count($pairs); $i += 2) {
            if (is_string($pairs[$i])) {
                $out[$pairs[$i]] = is_scalar($pairs[$i + 1]) ? (string) $pairs[$i + 1] : '';
            }
        }

        return $out;
    }

    /** java.util.ArrayList: the capacity as block data, then the elements. */
    private function listItems(stdClass $list): array
    {
        return array_values(array_filter(
            $list->data['java.util.ArrayList'] ?? [],
            fn ($part) => ! $part instanceof JavaBlock,
        ));
    }

    private function blockOf(stdClass $object, string $class): string
    {
        return implode('', array_map(
            fn (JavaBlock $part) => $part->bytes,
            array_filter($object->data[$class] ?? [], fn ($part) => $part instanceof JavaBlock),
        ));
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    private static function signed32(int $value): int
    {
        return $value >= 0x80000000 ? $value - 0x100000000 : $value;
    }

    // ------------------------------------------------------------------
    // The Java object stream
    // ------------------------------------------------------------------

    /**
     * One object from the stream: null, a string, or an object as a stdClass
     * with `class`, `fields` (every class's fields, by name) and `data` (what
     * each class's own writeObject / writeExternal wrote, by class name).
     */
    private function value(): mixed
    {
        if (++$this->depth > self::MAX_DEPTH) {
            throw new TicketDecodeException('The ticket is nested too deeply to be real.');
        }

        try {
            $tag = $this->byte();

            return match ($tag) {
                self::TC_NULL => null,
                self::TC_REFERENCE => $this->reference(),
                self::TC_STRING => $this->newString($this->uint16()),
                self::TC_LONGSTRING => $this->newString($this->int64()),
                self::TC_OBJECT => $this->newObject(),
                self::TC_ARRAY => $this->newArray(),
                self::TC_CLASSDESC => $this->newClassDesc(),
                default => throw new TicketDecodeException(sprintf('Unexpected byte 0x%02X in the ticket.', $tag)),
            };
        } finally {
            $this->depth--;
        }
    }

    private function reference(): mixed
    {
        $handle = $this->uint32();

        if (! array_key_exists($handle, $this->handles)) {
            throw new TicketDecodeException('The ticket refers back to something it never wrote.');
        }

        return $this->handles[$handle];
    }

    private function newString(int $length): string
    {
        $string = self::fromModifiedUtf8($this->take($length));
        $this->handles[self::BASE_HANDLE + count($this->handles)] = $string;

        return $string;
    }

    private function newObject(): stdClass
    {
        $desc = $this->classDesc();

        if ($desc === null) {
            throw new TicketDecodeException('An object in the ticket has no class.');
        }

        $object = new stdClass;
        $object->class = $desc->name;
        $object->fields = [];
        $object->data = [];
        $this->handles[self::BASE_HANDLE + count($this->handles)] = $object;

        // Java writes the topmost superclass first.
        $chain = [];
        for ($class = $desc; $class !== null; $class = $class->super) {
            array_unshift($chain, $class);
        }

        foreach ($chain as $class) {
            if ($class->flags & self::SC_SERIALIZABLE) {
                foreach ($class->fields as [$type, $name]) {
                    $object->fields[$name] = $this->fieldValue($type);
                }
                if ($class->flags & self::SC_WRITE_METHOD) {
                    $object->data[$class->name] = $this->annotations();
                }
            } elseif (($class->flags & self::SC_EXTERNALIZABLE) && ($class->flags & self::SC_BLOCK_DATA)) {
                $object->data[$class->name] = $this->annotations();
            } else {
                throw new TicketDecodeException('A class in the ticket is written in a way this reader does not know.');
            }
        }

        return $object;
    }

    /** An array of primitives or objects; uniCenta's ticket classes hold none, a customer's might. */
    private function newArray(): array
    {
        $desc = $this->classDesc();

        if ($desc === null || ! str_starts_with($desc->name, '[')) {
            throw new TicketDecodeException('An array in the ticket has no element type.');
        }

        $handle = self::BASE_HANDLE + count($this->handles);
        $this->handles[$handle] = [];
        $length = $this->uint32();
        $type = $desc->name[1];
        $items = [];

        for ($i = 0; $i < $length; $i++) {
            $items[] = $this->fieldValue($type);
        }

        return $this->handles[$handle] = $items;
    }

    private function fieldValue(string $type): mixed
    {
        if ($type === 'L' || $type === '[') {
            return $this->value();
        }

        [$size, $format] = self::PRIMITIVES[$type]
            ?? throw new TicketDecodeException('A field in the ticket has a type this reader does not know.');

        $value = unpack($format, $this->take($size))[1];

        return $type === 'Z' ? $value !== 0 : $value;
    }

    /**
     * What a class's own write method wrote, up to its end marker: runs of raw
     * bytes (JavaBlock) and objects, in order.
     *
     * @return list<mixed>
     */
    private function annotations(): array
    {
        $parts = [];

        while (true) {
            $tag = ord($this->peek());

            if ($tag === self::TC_ENDBLOCKDATA) {
                $this->at++;

                return $parts;
            }

            if ($tag === self::TC_BLOCKDATA) {
                $this->at++;
                $parts[] = new JavaBlock($this->take($this->byte()));
            } elseif ($tag === self::TC_BLOCKDATALONG) {
                $this->at++;
                $parts[] = new JavaBlock($this->take($this->uint32()));
            } else {
                $parts[] = $this->value();
            }
        }
    }

    /** A class descriptor, a reference to one already seen, or null. */
    private function classDesc(): ?stdClass
    {
        $tag = $this->byte();

        if ($tag === self::TC_NULL) {
            return null;
        }

        if ($tag === self::TC_REFERENCE) {
            $desc = $this->reference();

            if (! $desc instanceof stdClass || ! isset($desc->flags)) {
                throw new TicketDecodeException('A class reference in the ticket points at something else.');
            }

            return $desc;
        }

        if ($tag !== self::TC_CLASSDESC) {
            throw new TicketDecodeException(sprintf('Unexpected byte 0x%02X where a class was expected.', $tag));
        }

        return $this->newClassDesc();
    }

    private function newClassDesc(): stdClass
    {
        $desc = new stdClass;
        $desc->name = $this->take($this->uint16());
        $this->take(8);                                  // serialVersionUID: not ours to judge
        $this->handles[self::BASE_HANDLE + count($this->handles)] = $desc;
        $desc->flags = $this->byte();
        $desc->fields = [];

        $count = $this->uint16();

        for ($i = 0; $i < $count; $i++) {
            $type = chr($this->byte());
            $name = $this->take($this->uint16());

            if ($type === 'L' || $type === '[') {
                $this->value();                          // the field's type string
            }

            $desc->fields[] = [$type, $name];
        }

        $this->annotations();                            // class annotations: none in practice
        $desc->super = $this->classDesc();

        return $desc;
    }

    private function take(int $length): string
    {
        if ($length < 0 || $this->at + $length > strlen($this->in)) {
            throw new TicketDecodeException('The ticket is cut short.');
        }

        $bytes = substr($this->in, $this->at, $length);
        $this->at += $length;

        return $bytes;
    }

    private function peek(): string
    {
        if ($this->at >= strlen($this->in)) {
            throw new TicketDecodeException('The ticket is cut short.');
        }

        return $this->in[$this->at];
    }

    private function byte(): int
    {
        return ord($this->take(1));
    }

    private function uint16(): int
    {
        return unpack('n', $this->take(2))[1];
    }

    private function uint32(): int
    {
        return unpack('N', $this->take(4))[1];
    }

    private function int64(): int
    {
        return unpack('J', $this->take(8))[1];
    }

    /**
     * Java's "modified UTF-8" back to UTF-8: a NUL comes as two bytes, and a
     * character outside the basic plane as two three-byte surrogates.
     */
    private static function fromModifiedUtf8(string $bytes): string
    {
        if (! str_contains($bytes, "\xC0\x80") && ! str_contains($bytes, "\xED")) {
            return $bytes;
        }

        $bytes = str_replace("\xC0\x80", "\0", $bytes);

        return preg_replace_callback(
            '/\xED([\xA0-\xAF])([\x80-\xBF])\xED([\xB0-\xBF])([\x80-\xBF])/',
            function (array $m) {
                $high = 0xD000 | ((ord($m[1]) & 0x3F) << 6) | (ord($m[2]) & 0x3F);
                $low = 0xD000 | ((ord($m[3]) & 0x3F) << 6) | (ord($m[4]) & 0x3F);

                return mb_chr(0x10000 + (($high - 0xD800) << 10) + ($low - 0xDC00), 'UTF-8');
            },
            $bytes,
        ) ?? $bytes;
    }
}
