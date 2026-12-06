<?php
declare(strict_types=1);
namespace LLC\Media\ComfyUI\VideoAdapters;
use LLC\Media\ComfyUI\WorkflowGraph;
use LLC\Media\ComfyUI\Adapters\AdapterSupport;
use LLC\Media\ComfyUI\Adapters\AdapterInterface;

/** LTX 2.5 T2V: preserve prompt switch, audio timing and both sampling stages. */
final class LTX25Adapter implements AdapterInterface {
    public function id(): string { return 'ltx-2.5'; }
    public function inspect(WorkflowGraph $graph, string $action): ?array {
        if (!in_array($action,['generate','edit'],true)) return null;
        $w=$graph->nodes();
        if (!$graph->first(fn($id,$n)=>($n['class_type']??'')==='EmptyLTXVLatentVideo')) return null;
        if (!AdapterSupport::unetNameContains($graph,'ltx-2.5') && !AdapterSupport::unetNameContains($graph,'ltx_2.5')) return null;
        try { $b=self::inspectLtx($w); } catch (\RuntimeException $e) { return null; }
        $bindings=[];
        foreach (['prompt'=>['prompt','value','string'],'negative_prompt'=>['negative','text','string'],'fps'=>['fps','value','int'],'duration'=>['duration','value','int'],'seed'=>['seed','noise_seed','int'],'width'=>['width','value','int'],'height'=>['height','value','int'],'aspect_ratio'=>['res','aspect_ratio','string'],'megapixels'=>['res','megapixels','float']] as $param=>$spec) {
            [$key,$input,$cast]=$spec; $id=$b[$key]; if ($id==='') continue;
            if (in_array($param,['aspect_ratio','megapixels'],true) && (!$graph->isLink($w[$b['width']]['inputs']['value']??null) || !$graph->isLink($w[$b['height']]['inputs']['value']??null))) continue;
            $bindings[]=AdapterSupport::nodeBinding($param,[$id,$w[$id]],$input,$cast);
        }
        return ['id'=>$this->id().($b['upscale']?'-upscale':'-direct'),'bindings'=>$bindings,'dimension_multiple'=>$b['upscale']?64:32,'ltx_timing'=>true];
    }
    private static function find(array $w, string $class, ?string $title = null): string {
        $ids=[];
        foreach ($w as $id=>$n) {
            if (($n['class_type']??null)===$class && ($title===null || ($n['_meta']['title']??null)===$title)) $ids[]=(string)$id;
        }
        if (count($ids)!==1) throw new \RuntimeException('LTX 2.5 workflow: expected exactly one '.($title??$class).' node');
        return $ids[0];
    }
    private static function inspectLtx(array $w): array {
        if (!$w || count($w)>1000 || isset($w['nodes'])) throw new \RuntimeException('Use ComfyUI API-format JSON (not the editor workflow).');
        foreach ($w as $id=>$n) {
            if (!is_array($n) || !is_string($n['class_type']??null) || !is_array($n['inputs']??null)) throw new \RuntimeException('Invalid API workflow node: '.$id);
        }
        $save=self::find($w,'SaveVideo');
        $create=self::find($w,'CreateVideo');
        $latent=self::find($w,'EmptyLTXVLatentVideo');
        $audio=self::find($w,'LTXVEmptyLatentAudio');
        $prompt=self::find($w,'PrimitiveStringMultiline','Prompt');
        $fps=self::find($w,'PrimitiveInt','Frame Rate');
        $duration=self::find($w,'PrimitiveInt','Duration');
        $width=self::find($w,'PrimitiveInt','Width');
        $height=self::find($w,'PrimitiveInt','Height');
        try { $res=self::find($w,'ResolutionSelector'); } catch (\RuntimeException $e) { $res=''; }
        $conditioning=self::find($w,'LTXVConditioning');
        $negative=(string)($w[$conditioning]['inputs']['negative'][0]??'');
        if (($w[$negative]['class_type']??'')!=='CLIPTextEncode' || !is_string($w[$negative]['inputs']['text']??null)) $negative='';
        $noise=[];$upscale=false;
        foreach ($w as $id=>$n) {
            if ($n['class_type']==='LTXVLatentUpsampler') $upscale=true;
            if ($n['class_type']==='RandomNoise') $noise[]=(string)$id;
        }
        // Trace the first sampler by its latent input, not by arbitrary node order.
        $concat=self::findInitialConcat($w,$latent);
        $primary=[];
        foreach ($w as $n) if ($n['class_type']==='SamplerCustomAdvanced' && (string)($n['inputs']['latent_image'][0]??'')===$concat) $primary[]=(string)($n['inputs']['noise'][0]??'');
        if (count($primary)!==1 || !in_array($primary[0],$noise,true)) throw new \RuntimeException('Cannot identify the first LTX sampler seed.');
        foreach ([$prompt,$fps,$duration] as $id) if (!array_key_exists('value',$w[$id]['inputs']) || is_array($w[$id]['inputs']['value'])) throw new \RuntimeException('Expected an editable primitive: '.$id);
        if ((string)($w[$save]['inputs']['video'][0]??'')!==$create) throw new \RuntimeException('SaveVideo must be connected to CreateVideo.');
        if ($res!=='' && !isset($w[$res]['inputs']['aspect_ratio'],$w[$res]['inputs']['megapixels'])) $res='';
        return compact('save','create','latent','audio','prompt','negative','fps','duration','width','height','res','upscale')+['seed'=>$primary[0]];
    }
    private static function findInitialConcat(array $w,string $latent): string {
        foreach ($w as $id=>$n) if ($n['class_type']==='LTXVConcatAVLatent') {
            $src=(string)($n['inputs']['video_latent'][0]??'');
            // I2V conditions the initial latent before concatenating audio.
            if (($w[$src]['class_type']??'')==='LTXVImgToVideoInplace') $src=(string)($w[$src]['inputs']['latent'][0]??'');
            if ($src===$latent) return (string)$id;
        }
        throw new \RuntimeException('Initial audiovisual latent connection missing.');
    }
}
