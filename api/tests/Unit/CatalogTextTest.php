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
        $this->assertSame(['Vial×1*'], $summary('', 'injection'));
        // Bottles and tubes several to a box keep their name; the outer pack is a Box.
        $this->assertSame(['Bottle×1', 'Box×20*'], $summary('20', 'solution'));
        $this->assertSame(['Tube×1', 'Box×12*'], $summary("12's", 'ointment'));
        $this->assertSame(['Bottle×1', 'Pack×10', 'Box×20*'], $summary('2x10', 'drops'));
        // A count with its word ("30 Tablets", as on supplement labels) and volumes without a form.
        $this->assertSame(['Tablet×1', 'Pack×30*'], $summary('30 Tablets'));
        $this->assertSame(['Capsule×1', 'Pack×60*'], $summary('60 Capsules'));
        $this->assertSame(['Softgel×1', 'Pack×30*'], $summary('30 Softgels'));
        $this->assertSame(['Gummy×1', 'Pack×30*'], $summary('30 gummies'));
        $this->assertSame(['Sachet×1', 'Pack×30*'], $summary('30 Sachets', 'powder'));
        $this->assertSame(['Bottle×1*'], $summary('120 mL'));
        $this->assertSame(['Pack×1*'], $summary('200 g (25 Servings)'));
        $this->assertSame('capsule', CatalogText::formFromPack('30 Softgels'));
        $this->assertNull(CatalogText::formFromPack('30 Gummies'));
    }

    public function test_match_keys_read_abbreviated_form_words_anywhere(): void
    {
        $this->assertSame(CatalogText::matchKey('Apifocus Syrup'), CatalogText::matchKey('Apifocus Syp.'));
        $this->assertSame(CatalogText::matchKey('Yum-Z Syrup'), CatalogText::matchKey('yum z syr'));
        $this->assertSame(CatalogText::matchKey('Risek Capsule', '20mg'), CatalogText::matchKey('Risek Caps', '20 mg'));
    }

    public function test_search_words_drop_form_words_unless_nothing_else_is_typed(): void
    {
        $this->assertSame(['apifocus'], array_column(CatalogText::searchWords('apifocus syp'), 'key'));
        $this->assertSame([['text' => 'Yum-Z', 'key' => 'yumz']], CatalogText::searchWords(' Yum-Z  syrup'));
        $this->assertSame(['syp'], array_column(CatalogText::searchWords('syp'), 'key'));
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
