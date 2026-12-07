<?php
declare(strict_types=1);

namespace App\Tests\Twig;

use EZSLab\Twig\KeyNotationExtension;
use PHPUnit\Framework\TestCase;

final class KeyNotationExtensionTest extends TestCase
{
    /** Notation compacte anglaise par défaut : « Si mineur » -> « Bm », jamais « B minor ». */
    public function testSymbolCompactEnglish(): void
    {
        $this->assertSame('Bm', KeyNotationExtension::toSymbol('Si mineur'));
        $this->assertSame('Bm', KeyNotationExtension::toSymbol('B minor'));
        $this->assertSame('Bm', KeyNotationExtension::toSymbol('Bm'));
        $this->assertSame('C', KeyNotationExtension::toSymbol('Do majeur'));
        $this->assertSame('C', KeyNotationExtension::toSymbol('C major'));
        $this->assertSame('Am', KeyNotationExtension::toSymbol('La mineur'));
        $this->assertSame('F#', KeyNotationExtension::toSymbol('Fa# majeur') === 'F#' ? 'F#' : KeyNotationExtension::toSymbol('Fa dièse majeur'));
    }

    /** La table de correspondance FR<->EN reste disponible pour le rapprochement. */
    public function testAltCorrespondencePreserved(): void
    {
        $ext = new KeyNotationExtension();
        $this->assertSame('B minor', $ext->alt('Si mineur'));
        $this->assertSame('Si mineur', $ext->alt('B minor'));
        $this->assertSame('C major', $ext->alt('Do majeur'));
    }
}
