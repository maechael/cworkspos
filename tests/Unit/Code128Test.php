<?php

namespace Tests\Unit;

use App\Support\Code128;
use PHPUnit\Framework\TestCase;

class Code128Test extends TestCase
{
    public function test_every_pattern_has_the_right_width(): void
    {
        $this->assertCount(107, Code128::PATTERNS);
        foreach (Code128::PATTERNS as $value => $pattern) {
            $this->assertSame($value === 106 ? 13 : 11, array_sum(str_split($pattern)), "pattern $value");
        }
    }

    public function test_the_check_value_follows_the_standard(): void
    {
        // 104 + 48·1 + 42·2 + 42·3 + 17·4 + 18·5 + 19·6 + 35·7 = 879, and 879 mod 103 = 55
        $this->assertSame([104, 48, 42, 42, 17, 18, 19, 35, 55, 106], Code128::values('PJJ123C'));
    }
}
