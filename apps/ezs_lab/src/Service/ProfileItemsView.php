<?php

declare(strict_types=1);
namespace EZSLab\Service;

use Symfony\Component\Process\Process;
use Psr\Log\LoggerInterface;

/** Presentation only; canonical assembly and validation remain in E04 Python. */
final class ProfileItemsView
{
    public function __construct(private readonly Database $db, private readonly LoggerInterface $logger) {}

    public function build(?array $run): array
    {
        if (!$run || ($run['state'] ?? null) !== 'done') return ['status'=>'pending','rows'=>[]];
        // Le résultat canonique d'un run terminé est immuable : cache fichier validé par
        // updated_at du run, pour éviter un sous-processus Python (~1 s) à chaque rendu.
        $cacheFile = dirname(__DIR__, 4) . '/var/cache/ezs_lab/profile_view_' . (int) $run['id'] . '.json';
        $stamp = (string) ($run['finished_at'] ?? $run['created_at'] ?? '');
        $cached = is_file($cacheFile) ? json_decode((string) @file_get_contents($cacheFile), true) : null;
        if (is_array($cached) && ($cached['updated_at'] ?? null) === $stamp && is_array($cached['result'] ?? null)) {
            $result = $cached['result'];
            $rows = self::rows($result);
            $historical = !array_key_exists('scientific_items', $run['diagnostics']['profile_view'] ?? []);
            return ['status'=>$historical?'historical':'ready','rows'=>$rows];
        }
        try {
            $root = dirname(__DIR__, 2);
            $python = (string)(getenv('EZSTUDIO_PROFILE_PYTHON') ?: ($_SERVER['EZSTUDIO_PROFILE_PYTHON'] ?? '') ?: 'H:/Python/pythoncore-3.14-64/python.exe');
            $process = new Process([$python, '-B', $root.'/scripts/read-profile-result.py', '--database', $this->db->path(), '--run-id', (string)(int)$run['id']], $root, ['PYTHONUTF8'=>'1','PYTHONIOENCODING'=>'utf-8']);
            $process->setTimeout(10);
            $process->mustRun();
            $result = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
            if (($result['schema'] ?? null) !== 'ezstudio.profile.result.v1' || ($result['run_id'] ?? null) !== (int)$run['id'] || ($result['song_id'] ?? null) !== (int)$run['song_id']) throw new \RuntimeException('profile_items_identity_mismatch');
            @file_put_contents($cacheFile, json_encode(['updated_at' => $stamp, 'result' => $result], JSON_UNESCAPED_UNICODE));
            $rows = self::rows($result);
            $historical = !array_key_exists('scientific_items', $run['diagnostics']['profile_view'] ?? []);
            return ['status'=>$historical?'historical':'ready','rows'=>$rows];
        } catch (\Throwable $e) {
            $this->logger->warning('PROFILE canonical result unavailable', ['run_id'=>$run['id'] ?? null,'exception_type'=>get_class($e)]);
            return ['status'=>'error','rows'=>[]];
        }
    }

    public static function rows(array $result): array
    {
        $rows=[];
        foreach (['1','1a','1b','1c','2','3','4','5','6','7','8','9'] as $id) {
            $item=$result['items'][$id]; $v=$item['value']; $parts=[]; $lines=[];
            $documentary = $item['state'] === 'known' && count(array_filter($item['provenance'], static fn($p) => ($p['kind'] ?? null) === 'documentary')) > 0;
            $literal=static fn($x, bool $doc=false)=>['text'=>(string)$x,'translate'=>false,'documentary'=>$doc];
            $key=static fn($x)=>['text'=>$x,'translate'=>true];
            if ($item['state'] !== 'known') $parts[]=$key('state_'.$item['state']);
            else switch ($id) {
                case '1':
                    $parts[]=$literal($v['title']);
                    foreach ($v['artists'] as $artist) $parts[]=$literal($artist);
                    $parts[]=$v['recording_version']===null?$key('version_unknown'):$literal($v['recording_version'], $documentary); break;
                case '1a': case '1b': case '1c': foreach($v as $name) $parts[]=$literal($name, $documentary); break;
                case '2': $parts[]=$literal(sprintf('%d:%02d (%.3f s)',floor($v/60),floor(fmod($v,60)),$v)); break;
                case '3': $parts[]=$literal($v['numerator'].'/'.$v['denominator']); break;
                case '4':
                    if($v['primary_bpm']!==null){$parts[]=$literal(round($v['primary_bpm']).' BPM');$parts[]=$key('unit_'.$v['beat_unit']);} else $parts[]=$key('primary_unknown');
                    if($v['tracker_bpm']!==null){$parts[]=$key('tracker');$parts[]=$literal(round($v['tracker_bpm']).' BPM');} break;
                case '5':
                    $sym=\EZSLab\Twig\KeyNotationExtension::toSymbol($v['tonic'].' '.$v['mode']);
                    if (isset($v['modulation']) && is_string($v['modulation']) && $v['modulation'] !== '') { $sym .= ' → ' . \EZSLab\Twig\KeyNotationExtension::toSymbol($v['modulation']); }
                    $parts[]=$literal($sym); $lines[]=[['text'=>$sym,'translate'=>false]];
                    if (isset($v['timeline']) && is_array($v['timeline']) && count($v['timeline'])>1) {
                        $mmss=static fn($s)=>sprintf('%d:%02d',floor(((float)$s)/60),floor(fmod((float)$s,60)));
                        $passages=[];
                        foreach ($v['timeline'] as $seg) { if (!is_array($seg) || !isset($seg['label'])) continue;
                            $passages[]=\EZSLab\Twig\KeyNotationExtension::toSymbol((string)$seg['label']).' ('.$mmss($seg['start_seconds']??0).'–'.$mmss($seg['end_seconds']??0).')'; }
                        if ($passages!==[]) { $line=implode(' → ',$passages); $parts[]=$literal($line); $lines[]=[['text'=>$line,'translate'=>false]]; }
                    }
                    break;
                case '6': foreach($v as $genre) {
                    $labels=array_values(array_unique(array_filter([$genre['family'],$genre['genre'],$genre['subgenre']],static fn($x)=>$x!==null)));
                    $parts[]=$literal(implode(' / ',$labels));
                    $lines[]=array_map(static fn($x)=>['text'=>$x,'translate'=>false,'taxonomy'=>true],$labels);
                } break;
                // Item 7 : on affiche UNIQUEMENT ce qui est stocké en BDD (sex_label persisté
                // par le pipeline). Aucune valeur n'est reconstituée ici.
                case '7': if (isset($v['pitch']) && is_array($v['pitch']) && ($v['pitch']['sex_label'] ?? null) !== null) { $f0 = $v['pitch']['f0_sex_ref_hz'] ?? $v['pitch']['f0_median_hz'] ?? null; $parts[] = $literal((string)$v['pitch']['sex_label'] . ($f0 !== null ? ' (F0 ~' . round((float)$f0) . ' Hz)' : '')); break; } // sinon retombe sur le rendu liste stocké
                case '8': case '9':
                    $parts[]=$key('coverage_'.$v['coverage']); $lines[]=[$parts[0]];
                    foreach($v['entries'] as $part){ $start=count($parts);
                        if($id==='9') $parts[]=$literal($part['instrument']??$part['family']);
                        else {$parts[]=$key('role_'.$part['role']);$parts[]=$key('delivery_'.$part['delivery']);$parts[]=$key('articulation_'.$part['articulation']); if($part['languages']!==null) $parts[]=$literal(implode(', ',$part['languages']));}
                        $parts[]=$key('presence_'.$part['presence']);
                        $line=array_slice($parts,$start); if($id==='9') $line[0]['taxonomy']=true; $lines[]=$line;
                    } break;
            }
            $confidence=$item['confidence'];
            if($confidence['kind']==='calibrated') { $parts[]=$literal(sprintf('%.1f %%',100*$confidence['value'])); if($lines!==[]) $lines[]=[$parts[count($parts)-1]]; }
            $rows[]=['label'=>'item_'.$id,'parts'=>$parts,'lines'=>$lines?:[$parts],'detail'=>'confidence_'.$confidence['kind']];
        }
        return $rows;
    }
}
