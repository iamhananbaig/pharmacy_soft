<?php

namespace Tests\Unit;

use App\Support\ExpiryDate;
use App\Support\Gs1;
use PHPUnit\Framework\TestCase;

class StockParsingTest extends TestCase
{
    public function test_gs1_with_separator_symbology_prefix_and_brackets(): void
    {
        $expected = ['gtin' => '04006381333931', 'batch_no' => 'AB12', 'expiry_date' => '2027-12-31', 'mfg_date' => null, 'serial' => 'X9'];
        $this->assertSame($expected, Gs1::parse(']d2010400638133393117271231'."10AB12\x1D21X9"));
        $this->assertSame($expected, Gs1::parse('(01)04006381333931(17)271231(10)AB12(21)X9'));
        // FNC1 sent as a leading GS (some scanners, camera readers)
        $this->assertSame($expected, Gs1::parse("\x1D010400638133393117271231"."10AB12\x1D21X9"));
    }

    public function test_gs1_without_separator_and_day_00(): void
    {
        // Keyboard scanners drop the GS: batch runs to the end, but a trailing expiry is split off.
        $r = Gs1::parse('010400638133393110LOT7717270600');
        $this->assertSame(['LOT77', '2027-06-30'], [$r['batch_no'], $r['expiry_date']]);
        $this->assertNull(Gs1::parse('4006381333931'));
    }

    public function test_expiry_formats(): void
    {
        foreach ([
            '2027-12-31' => '2027-12-31', '31/12/2027' => '2027-12-31', '31-12-27' => '2027-12-31',
            '12/2027' => '2027-12-31', '2/27' => '2027-02-28', 'Dec-27' => '2027-12-31', 'December 2027' => '2027-12-31',
            '2027-06' => '2027-06-30', '31/02/2027' => null, 'soon' => null, '' => null,
            '28 Feb 2028' => '2028-02-28', '28-Feb-28' => '2028-02-28', '31-Sep-2027' => null, '12/31/2027' => null,
            // phone keypad, no separators
            '1227' => '2027-12-31', '122027' => '2027-12-31', '311227' => '2027-12-31', '31122027' => '2027-12-31',
            '0627' => '2027-06-30', '2027' => null, '123' => null,
        ] as $input => $expected) {
            $this->assertSame($expected, ExpiryDate::parse($input), "Parsing “{$input}”");
        }
    }
}
