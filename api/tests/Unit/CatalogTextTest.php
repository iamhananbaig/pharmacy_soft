<?php

namespace Tests\Unit;

use App\Support\Barcode;
use App\Support\CatalogText;
use PHPUnit\Framework\TestCase;

class CatalogTextTest extends TestCase
{
    public function test_match_key_ignores_case_spacing_punctuation_and_form_prefixes(): void
    {
        $key = CatalogText::matchKey('Panadol Extra', '500mg');
        $this->assertSame('panadolextra500mg', $key);
        $this->assertSame($key, CatalogText::matchKey('TAB. PANADOL-EXTRA', '500 MG'));
        $this->assertSame($key, CatalogText::matchKey('Tab Panadol Extra 500mg'));
    }

    public function test_parses_pack_sizes(): void
    {
        $summary = fn ($pack, $form = null) => array_map(
            fn ($u) => $u['name'].'×'.$u['multiplier'].($u['is_purchase_unit'] ? '*' : ''),
            CatalogText::parsePack($pack, $form),
        );

        $this->assertSame(['Tablet×1', 'Strip×10', 'Box×100*'], $summary('10x10'));
        $this->assertSame(['Capsule×1', 'Strip×14*'], $summary('1 x 14', 'capsule'));
        $this->assertSame(['Tablet×1', 'Pack×20*'], $summary("20's"));
        $this->assertSame(['Tablet×1', 'Pack×30*'], $summary('30'));
        $this->assertSame(['Bottle×1*'], $summary('120ml', 'syrup'));
        $this->assertSame(['Tube×1*'], $summary('', 'cream'));
        $this->assertSame(['Pack×1*'], $summary('1'));
    }

    public function test_ean13_and_internal_codes(): void
    {
        $this->assertTrue(Barcode::isEan13('4006381333931'));
        $this->assertFalse(Barcode::isEan13('4006381333932'));
        $this->assertSame('2000000000015', Barcode::internal(1));
        $this->assertTrue(Barcode::isEan13(Barcode::internal(987654)));
    }

    public function test_gtin_forms_are_tried(): void
    {
        $this->assertSame(['04006381333931', '4006381333931'], Barcode::candidates('04006381333931'));
        $this->assertSame(['4006381333931', '04006381333931'], Barcode::candidates(' 4006381333931 '));
        $this->assertSame(['ABC-1'], Barcode::candidates('ABC-1'));
    }
}
