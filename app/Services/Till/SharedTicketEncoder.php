<?php

namespace App\Services\Till;

use InvalidArgumentException;

/**
 * Writes a till ticket the way uniCenta oPOS 3.91.3 stores a pinned ticket in
 * SHAREDTICKETS.CONTENT: a Java object stream holding one
 * com.openbravo.pos.ticket.TicketInfo.
 *
 * Pure bytes in, bytes out; no database. The class names, field lists and
 * serialVersionUIDs in CLASSES are those of the 3.91.3 classes (and of the JDK
 * collections they hold). Another uniCenta version needs its own table: 5.0
 * moved everything to com.unicenta. Checked against the real classes with the
 * harness in tests/Fixtures/till-pins/harness; see
 * docs/features/till-pinned-tickets.md before changing anything here.
 */
final class SharedTicketEncoder
{
    private const STREAM_HEADER = "\xAC\xED\x00\x05";

    private const TC_NULL = "\x70";

    private const TC_REFERENCE = "\x71";

    private const TC_CLASSDESC = "\x72";

    private const TC_OBJECT = "\x73";

    private const TC_STRING = "\x74";

    private const TC_BLOCKDATA = "\x77";

    private const TC_ENDBLOCKDATA = "\x78";

    private const TC_LONGSTRING = "\x7C";

    private const BASE_HANDLE = 0x7E0000;

    private const SC_WRITE_METHOD = 0x01;

    private const SC_SERIALIZABLE = 0x02;

    private const SC_EXTERNALIZABLE = 0x04;

    private const SC_BLOCK_DATA = 0x08;

    private const STRING = 'Ljava/lang/String;';

    /**
     * name, serialVersionUID, flags, fields (type code, name, signature for
     * objects; primitives first, each group by name, as Java orders them) and
     * the superclass.
     */
    private const CLASSES = [
        'ticket' => [
            'name' => 'com.openbravo.pos.ticket.TicketInfo',
            'uid' => 2765650092387265178,
            'flags' => self::SC_EXTERNALIZABLE | self::SC_BLOCK_DATA,
            'fields' => [],
            'super' => null,
        ],
        'line' => [
            'name' => 'com.openbravo.pos.ticket.TicketLineInfo',
            'uid' => 6608012948284450199,
            'flags' => self::SC_SERIALIZABLE,
            'fields' => [
                ['I', 'm_iLine'],
                ['D', 'multiply'],
                ['D', 'price'],
                ['L', 'attributes', 'Ljava/util/Properties;'],
                ['L', 'attsetinstid', self::STRING],
                ['L', 'm_sTicket', self::STRING],
                ['L', 'productid', self::STRING],
                ['L', 'tax', 'Lcom/openbravo/pos/ticket/TaxInfo;'],
            ],
            'super' => null,
        ],
        'tax' => [
            'name' => 'com.openbravo.pos.ticket.TaxInfo',
            'uid' => -2705212098856473043,
            'flags' => self::SC_SERIALIZABLE,
            'fields' => [
                ['Z', 'cascade'],
                ['D', 'rate'],
                ['L', 'id', self::STRING],
                ['L', 'name', self::STRING],
                ['L', 'order', 'Ljava/lang/Integer;'],
                ['L', 'parentid', self::STRING],
                ['L', 'taxcategoryid', self::STRING],
                ['L', 'taxcustcategoryid', self::STRING],
            ],
            'super' => null,
        ],
        'date' => [
            'name' => 'java.util.Date',
            'uid' => 7523967970034938905,
            'flags' => self::SC_SERIALIZABLE | self::SC_WRITE_METHOD,
            'fields' => [],
            'super' => null,
        ],
        'properties' => [
            'name' => 'java.util.Properties',
            'uid' => 4112578634029874840,
            'flags' => self::SC_SERIALIZABLE,
            'fields' => [
                ['L', 'defaults', 'Ljava/util/Properties;'],
            ],
            'super' => 'hashtable',
        ],
        'hashtable' => [
            'name' => 'java.util.Hashtable',
            'uid' => 1421746759512286392,
            'flags' => self::SC_SERIALIZABLE | self::SC_WRITE_METHOD,
            'fields' => [
                ['F', 'loadFactor'],
                ['I', 'threshold'],
            ],
            'super' => null,
        ],
        'list' => [
            'name' => 'java.util.ArrayList',
            'uid' => 8683452581122892189,
            'flags' => self::SC_SERIALIZABLE | self::SC_WRITE_METHOD,
            'fields' => [
                ['I', 'size'],
            ],
            'super' => null,
        ],
        'integer' => [
            'name' => 'java.lang.Integer',
            'uid' => 1360826667806852920,
            'flags' => self::SC_SERIALIZABLE,
            'fields' => [
                ['I', 'value'],
            ],
            'super' => 'number',
        ],
        'number' => [
            'name' => 'java.lang.Number',
            'uid' => -8742448824652078965,
            'flags' => self::SC_SERIALIZABLE,
            'fields' => [],
            'super' => null,
        ],
    ];

    private string $out = '';

    private int $nextHandle = self::BASE_HANDLE;

    /** @var array<string, int> class key => handle of its descriptor */
    private array $classHandles = [];

    /** @var array<string, int> field signature => handle of its string */
    private array $signatureHandles = [];

    /**
     * @param  string  $ticketId  the ticket's own id; use the SHAREDTICKETS.ID
     * @param  int  $dateMillis  ticket date, milliseconds since the Unix epoch
     * @param  list<TillTicketLine>  $lines
     * @param  array<string, string>  $properties  ticket-level attributes
     */
    public function encode(string $ticketId, int $dateMillis, array $lines, array $properties = []): string
    {
        if ($ticketId === '') {
            throw new InvalidArgumentException('A ticket needs an id.');
        }

        $this->out = self::STREAM_HEADER;
        $this->nextHandle = self::BASE_HANDLE;
        $this->classHandles = [];
        $this->signatureHandles = [];

        // TicketInfo.writeExternal(): id, type, number, customer, date,
        // attributes, lines. Primitives travel in block data.
        $this->startObject('ticket');
        $this->string($ticketId);
        $this->block(pack('N', 0).pack('N', 0));   // RECEIPT_NORMAL, ticket number 0
        $this->out .= self::TC_NULL;                // no customer
        $this->date($dateMillis);
        $this->properties($properties);
        $this->lines($ticketId, $lines);
        $this->out .= self::TC_ENDBLOCKDATA;

        return $this->out;
    }

    /** @param  list<TillTicketLine>  $lines */
    private function lines(string $ticketId, array $lines): void
    {
        $lines = array_values($lines);
        $count = count($lines);

        $this->startObject('list');
        $this->out .= pack('N', $count);            // size
        $this->block(pack('N', $count));            // capacity
        foreach ($lines as $index => $line) {
            $this->line($ticketId, $index, $line);
        }
        $this->out .= self::TC_ENDBLOCKDATA;
    }

    private function line(string $ticketId, int $index, TillTicketLine $line): void
    {
        if (! is_finite($line->multiply) || ! is_finite($line->price)) {
            throw new InvalidArgumentException('A ticket line needs a finite quantity and price.');
        }

        $this->startObject('line');
        $this->out .= pack('N', $index);            // m_iLine
        $this->out .= pack('E', $line->multiply);
        $this->out .= pack('E', $line->price);
        $this->properties($line->properties);       // attributes
        $this->out .= self::TC_NULL;                // attsetinstid
        $this->string($ticketId);                   // m_sTicket
        $this->string($line->productId);            // productid
        $this->tax($line->tax);
    }

    private function tax(TillTax $tax): void
    {
        $this->startObject('tax');
        $this->out .= $tax->cascade ? "\x01" : "\x00";
        $this->out .= pack('E', $tax->rate);
        $this->string($tax->id);
        $this->string($tax->name);
        if ($tax->order === null) {
            $this->out .= self::TC_NULL;
        } else {
            $this->startObject('integer');
            $this->out .= pack('N', $tax->order);
        }
        $this->string($tax->parentId);
        $this->string($tax->categoryId);
        $this->string($tax->customerCategoryId);
    }

    private function date(int $millis): void
    {
        $this->startObject('date');
        $this->block(pack('J', $millis));
        $this->out .= self::TC_ENDBLOCKDATA;
    }

    /**
     * java.util.Properties: the Hashtable part (load factor, threshold, then
     * capacity, count and the pairs as written by Hashtable.writeObject), then
     * Properties' own `defaults`, which is null.
     *
     * @param  array<string, string>  $properties
     */
    private function properties(array $properties): void
    {
        $count = count($properties);
        $capacity = 11;
        while ($count > (int) ($capacity * 0.75)) {
            $capacity = $capacity * 2 + 1;
        }

        $this->startObject('properties');
        $this->out .= pack('G', 0.75);
        $this->out .= pack('N', (int) ($capacity * 0.75));
        $this->block(pack('N', $capacity).pack('N', $count));
        foreach ($properties as $key => $value) {
            $this->string((string) $key);
            $this->string((string) $value);
        }
        $this->out .= self::TC_ENDBLOCKDATA;
        $this->out .= self::TC_NULL;                // defaults
    }

    /** TC_OBJECT and its class descriptor; the object takes the next handle. */
    private function startObject(string $class): void
    {
        $this->out .= self::TC_OBJECT;
        $this->classDesc($class);
        $this->nextHandle++;
    }

    private function classDesc(?string $class): void
    {
        if ($class === null) {
            $this->out .= self::TC_NULL;

            return;
        }

        if (isset($this->classHandles[$class])) {
            $this->out .= self::TC_REFERENCE.pack('N', $this->classHandles[$class]);

            return;
        }

        $desc = self::CLASSES[$class];

        $this->out .= self::TC_CLASSDESC.self::utf($desc['name']).pack('J', $desc['uid']);
        $this->classHandles[$class] = $this->nextHandle++;
        $this->out .= chr($desc['flags']).pack('n', count($desc['fields']));

        foreach ($desc['fields'] as $field) {
            $this->out .= $field[0].self::utf($field[1]);
            if (isset($field[2])) {
                $this->signature($field[2]);
            }
        }

        $this->out .= self::TC_ENDBLOCKDATA;        // no class annotations
        $this->classDesc($desc['super']);
    }

    /** A field's type string; Java writes each one once and refers back to it. */
    private function signature(string $signature): void
    {
        if (isset($this->signatureHandles[$signature])) {
            $this->out .= self::TC_REFERENCE.pack('N', $this->signatureHandles[$signature]);

            return;
        }

        $this->out .= self::TC_STRING.self::utf($signature);
        $this->signatureHandles[$signature] = $this->nextHandle++;
    }

    private function string(?string $value): void
    {
        if ($value === null) {
            $this->out .= self::TC_NULL;

            return;
        }

        $bytes = self::modifiedUtf8($value);

        $this->out .= strlen($bytes) <= 0xFFFF
            ? self::TC_STRING.pack('n', strlen($bytes)).$bytes
            : self::TC_LONGSTRING.pack('J', strlen($bytes)).$bytes;
        $this->nextHandle++;
    }

    private function block(string $bytes): void
    {
        $this->out .= self::TC_BLOCKDATA.chr(strlen($bytes)).$bytes;
    }

    /** A length-prefixed name inside a class descriptor (always short ASCII). */
    private static function utf(string $value): string
    {
        return pack('n', strlen($value)).$value;
    }

    /**
     * Java's "modified UTF-8": a NUL is two bytes, and a character outside the
     * basic plane is written as its two UTF-16 surrogates, three bytes each.
     */
    private static function modifiedUtf8(string $value): string
    {
        $value = mb_scrub($value, 'UTF-8');

        if (! preg_match('/[\x00\xF0-\xF7]/', $value)) {
            return $value;
        }

        $out = '';
        foreach (mb_str_split($value, 1, 'UTF-8') as $char) {
            if ($char === "\0") {
                $out .= "\xC0\x80";
            } elseif (strlen($char) === 4) {
                $code = mb_ord($char, 'UTF-8') - 0x10000;
                foreach ([0xD800 | ($code >> 10), 0xDC00 | ($code & 0x3FF)] as $unit) {
                    $out .= chr(0xE0 | ($unit >> 12)).chr(0x80 | (($unit >> 6) & 0x3F)).chr(0x80 | ($unit & 0x3F));
                }
            } else {
                $out .= $char;
            }
        }

        return $out;
    }
}
