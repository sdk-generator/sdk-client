<?php

declare(strict_types=1);

namespace SDKClient\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SDKClient\Serializers\FormSerializer;
use UnexpectedValueException;

final class FormSerializerTest extends TestCase
{
    public function testQueryEncodesValuesBeforeJoiningOnlyDeclaredLists(): void
    {
        $items = ['a,b', 'niño', 'a + b', 'x&y/z', true, false];
        $query = ['id' => 1, 'q/x' => $items, 'tag' => ['a', 'b'], 'empty' => [], 'blank' => ['']];
        self::assertSame(
            'id=1&q%2Fx=a%2Cb,ni%C3%B1o,a%20%2B%20b,x%26y%2Fz,true,false&tag=a&tag=b&blank=',
            FormSerializer::query($query, csv: ['q/x', 'empty', 'blank']),
        );
    }

    public function testFlatNamesAndRepeatedValuesArePreserved(): void
    {
        $fields = ['subject[]' => ['a', 'b'], 'tag' => ['a', 'b'], 'filter' => ['x' => 1]];
        $expected = 'subject%5B%5D=a&subject%5B%5D=b&tag=a&tag=b&filter%5Bx%5D=1';
        self::assertSame($expected, FormSerializer::query($fields));
        self::assertSame($expected, FormSerializer::serialize((object) $fields));
    }

    public function testNestedListsOfObjectsRetainExplicitNumericKeys(): void
    {
        $fields = ['items' => [(object) ['tax_rates' => (object) ['a', 'b']]]];
        $expected = 'items%5B0%5D%5Btax_rates%5D%5B0%5D=a&items%5B0%5D%5Btax_rates%5D%5B1%5D=b';
        self::assertSame($expected, FormSerializer::serialize($fields));
    }

    #[TestWith([''])]
    #[TestWith(['a][b'])]
    #[TestWith(['[x'])]
    #[TestWith(['x]'])]
    public function testNestedKeysCannotChangeTheFieldStructure(string $key): void
    {
        $this->expectException(UnexpectedValueException::class);
        FormSerializer::serialize(['items' => [['metadata' => (object) [$key => 'a']]]]);
    }

    public function testQueryExpansionCannotOverwriteAFlatField(): void
    {
        $this->expectException(UnexpectedValueException::class);
        FormSerializer::query(['filter' => ['x' => 1], 'filter[x]' => 2]);
    }

    public function testFormRejectsTheCollisionInReverseOrder(): void
    {
        $this->expectException(UnexpectedValueException::class);
        FormSerializer::serialize((object) ['filter[x]' => 1, 'filter' => ['x' => 2]]);
    }

    #[TestWith(['a,b'])]
    #[TestWith([['id' => 'a']])]
    #[TestWith([[null]])]
    #[TestWith([[['a']]])]
    #[TestWith([[INF]])]
    public function testInvalidCommaSeparatedItemsAreNeverStringified(mixed $items): void
    {
        $this->expectException(UnexpectedValueException::class);
        FormSerializer::query(['q' => $items], csv: ['q']);
    }
}
