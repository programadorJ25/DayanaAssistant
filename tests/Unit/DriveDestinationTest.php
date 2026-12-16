<?php

namespace Tests\Unit;

use App\Support\DriveDestination;
use App\Support\SampleImage;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class DriveDestinationTest extends TestCase
{
    public function test_expense_path_has_year_month_trip_and_leaf(): void
    {
        $d = DriveDestination::expense('TERMSA', '2026-12-16', 'Viaje a Hermosillo', 'comprobantes');

        $this->assertSame('gastos', $d->category);
        $this->assertSame('termsa', $d->workspace);
        $this->assertSame(
            ['Gastos', '2026', '12 - Diciembre', 'Viaje a Hermosillo', 'Comprobantes'],
            $d->relative
        );
        $this->assertSame('Comprobantes', $d->leafName());
    }

    public function test_months_are_ordered_and_in_spanish(): void
    {
        $this->assertSame('03 - Marzo', DriveDestination::expense('jh', '2026-03-01', 'V')->relative[2]);
        $this->assertSame('09 - Septiembre', DriveDestination::expense('jh', '2026-09-30', 'V')->relative[2]);
    }

    public function test_service_path_accepts_leaf_without_accent(): void
    {
        $d = DriveDestination::service('termsa', 'Peñoles', 'OT-123', 'fotografias');

        $this->assertSame(['Servicios', 'Peñoles', 'OT-123', 'Fotografías'], $d->relative);
        $this->assertSame('servicios', $d->category);
    }

    public function test_general_and_test_destinations(): void
    {
        $this->assertSame(['Documentos generales'], DriveDestination::general('jh')->relative);

        $test = DriveDestination::test();
        $this->assertNull($test->workspace);
        $this->assertSame(['Pruebas'], $test->relative);
        $this->assertSame('pruebas', $test->category);
    }

    public function test_unknown_leaves_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        DriveDestination::expense('jh', '2026-01-01', 'V', 'Secretos');
    }

    public function test_path_tricks_and_empty_names_are_neutralised(): void
    {
        $d = DriveDestination::service('jh', "../../etc", 'a/b\\c');

        $this->assertSame('.. .. etc', $d->relative[1]);
        $this->assertSame('a b c', $d->relative[2]);

        foreach (['', '   ', '..', '.'] as $bad) {
            try {
                DriveDestination::service('jh', $bad, 'OT');
                $this->fail("Aceptó «{$bad}»");
            } catch (InvalidArgumentException $e) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_the_sample_image_is_a_real_visible_png(): void
    {
        $png = SampleImage::png();
        $info = getimagesizefromstring($png);

        $this->assertSame('image/png', $info['mime']);
        $this->assertSame(480, $info[0]);
        $this->assertSame(270, $info[1]);
        $this->assertGreaterThan(1000, strlen($png));
        $this->assertSame("\x89PNG\r\n\x1a\n", substr($png, 0, 8));
    }
}
