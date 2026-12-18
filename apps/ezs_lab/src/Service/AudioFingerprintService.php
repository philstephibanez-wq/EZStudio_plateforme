<?php

declare(strict_types=1);

namespace EZSLab\Service;

/**
 * Empreinte Acoustid (Chromaprint) calculée EN LOCAL via le binaire fpcalc :
 * identifiant externe standard (MusicBrainz/acoustid), distinct du sha256
 * qui reste l'UID interne de la plateforme. Aucun envoi réseau ici.
 */
final class AudioFingerprintService
{
    private const FPCALC_CANDIDATES = [
        'fpcalc', // PATH
        'C:\Users\%USERNAME%\AppData\Local\Microsoft\WinGet\Packages\AcoustID.Chromaprint_Microsoft.Winget.Source_8wekyb3d8bbwe\chromaprint-fpcalc-1.6.2-windows-x86_64\fpcalc.exe',
        'C:\Program Files\Chromaprint\bin\fpcalc.exe',
        'C:\Program Files (x86)\Chromaprint\bin\fpcalc.exe',
    ];

    private ?string $fpcalc = null;

    /** Chemin du binaire fpcalc trouvé, ou null si indisponible. */
    public function binary(): ?string
    {
        if ($this->fpcalc !== null) return $this->fpcalc !== '' ? $this->fpcalc : null;
        $env = (string) (getenv('FPCALC_PATH') ?: '');
        $candidates = array_merge($env !== '' ? [$env] : [], self::FPCALC_CANDIDATES);
        foreach ($candidates as $c) {
            $c = str_replace('%USERNAME%', (string) (getenv('USERNAME') ?: ''), $c);
            if (is_file($c)) { $this->fpcalc = $c; return $c; }
            // 'fpcalc' nu : résolu via PATH
            if ($c === 'fpcalc') {
                $which = trim((string) @shell_exec('where fpcalc 2>NUL'));
                if ($which !== '') { $this->fpcalc = trim(explode("\n", $which)[0]); return $this->fpcalc; }
            }
        }
        $this->fpcalc = '';
        return null;
    }

    /** Empreinte Acoustid du fichier audio, ou null si fpcalc indisponible/échec. */
    public function fingerprint(string $audioPath): ?string
    {
        $bin = $this->binary();
        if ($bin === null || !is_file($audioPath)) return null;
        $cmd = escapeshellarg($bin) . ' -length 300 ' . escapeshellarg($audioPath) . ' 2>NUL';
        $out = (string) @shell_exec($cmd);
        if (!preg_match('/^FINGERPRINT=(AQ[A-Za-z0-9_\-]+)\s*$/m', $out, $m)) return null;
        return $m[1];
    }
}
