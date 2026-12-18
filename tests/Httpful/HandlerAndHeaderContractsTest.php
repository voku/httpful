<?php

declare(strict_types=1);

namespace Httpful\tests;

use Httpful\Exception\XmlParseException;
use Httpful\Handlers\CsvMimeHandler;
use Httpful\Handlers\XmlMimeHandler;
use Httpful\Headers;
use PHPUnit\Framework\TestCase;

/**
 * Exact output of the CSV and XML handlers, and the messages of the header validation.
 *
 * @internal
 */
final class HandlerAndHeaderContractsTest extends TestCase
{
    public function testCsvSerializeWritesTheHeaderRowOnce(): void
    {
        $csv = (new CsvMimeHandler())->serialize([
            ['a' => 'x1', 'b' => 'y1'],
            ['a' => 'x2', 'b' => 'y2'],
            ['a' => 'x3', 'b' => 'y3'],
        ]);

        static::assertSame("a,b\nx1,y1\nx2,y2\nx3,y3\n", $csv);
    }

    public function testXmlSerializeWrapsArraysAndScalarsInAResponseElement(): void
    {
        $handler = new XmlMimeHandler();

        static::assertSame(
            "<?xml version=\"1.0\"?>\n<response><array><a>x</a><b>TRUE</b><c>FALSE</c></array></response>\n",
            $handler->serialize(['a' => 'x', 'b' => true, 'c' => false])
        );
        static::assertSame("<?xml version=\"1.0\"?>\n<response>TRUE</response>\n", $handler->serialize(true));
        static::assertSame("<?xml version=\"1.0\"?>\n<response>FALSE</response>\n", $handler->serialize(false));
    }

    public function testXmlSerializeUsesTheClassNameAsRootForObjects(): void
    {
        $object = new \stdClass();
        $object->a = 'x';

        static::assertSame(
            "<?xml version=\"1.0\"?>\n<stdClass><a>x</a></stdClass>\n",
            (new XmlMimeHandler())->serialize($object)
        );
    }

    public function testXmlSerializeCleanWritesTheXmlDeclaration(): void
    {
        static::assertSame(
            "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<a>x</a>",
            (new XmlMimeHandler())->serialize_clean(['a' => 'x'])
        );
    }

    public function testXmlParseIsStrictByDefault(): void
    {
        $this->expectException(XmlParseException::class);
        $this->expectExceptionMessage('Unable to parse response as XML: <a><b></a>');

        // libxml would recover from this with LIBXML_PARSE_RECOVER (1) or with all options (-1)
        @(new XmlMimeHandler())->parse('<a><b></a>');
    }

    public function testXmlParseExceptionMessageStartsWithTheReason(): void
    {
        try {
            @(new XmlMimeHandler())->parse('not xml');
            static::fail('XmlParseException expected');
        } catch (XmlParseException $e) {
            static::assertSame('Unable to parse response as XML: not xml', $e->getMessage());
        }
    }

    public function testInvalidHeaderNameMessageNamesTheHeader(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Header name must be an RFC 7230 compatible string: bad name');

        new Headers(['bad name' => 'x']);
    }

    public function testInvalidSingleHeaderValueMessageNamesTheHeader(): void
    {
        try {
            (new Headers())->forceSet('X-Test', "bad\nvalue");
            static::fail('InvalidArgumentException expected');
        } catch (\InvalidArgumentException $e) {
            static::assertSame('Header values must be RFC 7230 compatible strings: X-Test', $e->getMessage());
        }
    }

    public function testInvalidHeaderValueInAListMessageNamesTheValue(): void
    {
        try {
            new Headers(['X-Test' => ['ok', "bad\nvalue"]]);
            static::fail('InvalidArgumentException expected');
        } catch (\InvalidArgumentException $e) {
            static::assertSame("Header values must be RFC 7230 compatible strings: bad\nvalue", $e->getMessage());
        }
    }
}
