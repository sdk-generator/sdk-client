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
