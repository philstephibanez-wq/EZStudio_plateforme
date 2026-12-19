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
        // 5a/5b (capo, accordage) : documentaires — JAMAIS calculés par l'analyse acoustique.
        // Lignes présentes pour l'alignement item/item avec l'expertise, état « non analysé ».
        foreach (['1','1a','1b','1c','2','3','4','5','5a','5b','6','7','8','9'] as $id) {
            $item=$result['items'][$id] ?? ['state'=>'not_analyzed','value'=>null,'provenance'=>[],'confidence'=>['kind'=>'not_calculated','value'=>null]];
            $v=$item['value']; $parts=[]; $lines=[];
            $documentary = $item['state'] === 'known' && count(array_filter($item['provenance'], static fn($p) => ($p['kind'] ?? null) === 'documentary')) > 0;
            $literal=static fn($x, bool $doc=false)=>['text'=>is_scalar($x)||$x===null?(string)$x:json_encode($x,JSON_UNESCAPED_UNICODE),'translate'=>false,'documentary'=>$doc];
            $key=static fn($x)=>['text'=>$x,'translate'=>true];
            // Formes legacy (runs antérieurs aux types canoniques) : rendu textuel de la
            // donnée stockée, sans jamais la réécrire ni inventer de valeur.
            $legacyText=static function (mixed $x) use ($id): ?string {
                if (!is_array($x) || array_is_list($x) === false && !isset($x['entries']) && !isset($x['pitch'])) return null;
                if (is_array($x) && array_is_list($x)) {
                    $out=[];
                    foreach ($x as $e) {
                        if (is_string($e)) { $out[]=$e; continue; }
                        if (is_array($e) && isset($e['genre'])) { $out[]=(string)$e['genre']; continue; }
                        if (is_array($e) && (isset($e['instrument']) || isset($e['id']))) { $out[]=(string)($e['instrument'] ?? $e['id']).(isset($e['presence'])?' ('.$e['presence'].')':''); continue; }
                        return null;
                    }
                    return $out===[]?null:implode(', ',$out);
                }
                if ($id==='7' && isset($x['pitch']['sex_hypothesis'])) return 'sexe: '.(string)$x['pitch']['sex_hypothesis'].' (f0 médiane '.round((float)$x['pitch']['f0_median_hz']).' Hz)';
                if (($id==='8'||$id==='9') && isset($x['coverage'],$x['entries']) && is_array($x['entries'])) {
                    $out=[];
                    foreach ($x['entries'] as $e) { if (is_array($e)&&(isset($e['id'])||isset($e['instrument']))) $out[]=(string)($e['instrument']??$e['id']).(isset($e['presence'])?' ('.$e['presence'].')':''); }
                    return 'couverture '.$x['coverage'].($out===[]?'':' : '.implode(', ',$out));
                }
                return null;
            };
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
                    $bpm=$v['bpm'] ?? $v['primary_bpm'] ?? null; $unit=$v['unit'] ?? $v['beat_unit'] ?? 'quarter';
                    if($bpm!==null){$parts[]=$literal(round($bpm).' BPM');$parts[]=$key('unit_'.$unit);} else $parts[]=$key('primary_unknown');
                    if(($v['tracker_bpm'] ?? null)!==null){$parts[]=$key('tracker');$parts[]=$literal(round($v['tracker_bpm']).' BPM');} break;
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
                case '6':
                    if (is_array($v) && !array_is_list($v)) { $t=$legacyText($v); if($t!==null){$parts[]=$literal($t,$documentary);break;} }
                    foreach($v as $genre) { $g=is_array($genre)?($legacyText([$genre])??json_encode($genre,JSON_UNESCAPED_UNICODE)):$genre; $parts[]=$literal($g); $lines[]=[['text'=>$g,'translate'=>false,'taxonomy'=>true]]; } break;
                // Item 7 : value est une CHAÎNE stockée en BDD (sex_label persisté par le
                // pipeline). On l'affiche telle quelle, aucune reconstitution.
                case '7':
                    if (is_array($v)) { $t=$legacyText($v); $parts[]=$literal($t ?? json_encode($v,JSON_UNESCAPED_UNICODE)); break; }
                    $parts[]=$literal($v); break;
                case '8': case '9':
                    if (is_array($v) && !array_is_list($v)) { $t=$legacyText($v); if($t!==null){foreach(explode(', ',$t) as $g){$parts[]=$literal($g);}break;} }
                    foreach($v as $part){ $start=count($parts); $parts[]=$literal($part); $line=array_slice($parts,$start); if($id==='9') $line[0]['taxonomy']=true; $lines[]=$line; } break;
            }
            $confidence=$item['confidence'];
            if($confidence['kind']==='calibrated') { $parts[]=$literal(sprintf('%.1f %%',100*$confidence['value'])); if($lines!==[]) $lines[]=[$parts[count($parts)-1]]; }
            $rows[]=['label'=>'item_'.$id,'parts'=>$parts,'lines'=>$lines?:[$parts],'detail'=>'confidence_'.$confidence['kind']];
        }
        return $rows;
    }
}
