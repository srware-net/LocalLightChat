<?php
declare(strict_types=1);
namespace LLC\Media\ComfyUI\VideoAdapters;

use LLC\Media\ComfyUI\WorkflowGraph;
use LLC\Media\ComfyUI\Adapters\AdapterInterface;
use LLC\Media\ComfyUI\Adapters\AdapterSupport;
use LLC\Media\ComfyUI\VideoAdapters\VideoAdapterSupport as V;

/** Shared native H3 conditioning for MiniMax, FastVideo FastH3 and Pika H3 Flex. */
final class MiniMaxH3VideoAdapter implements AdapterInterface {
    public function id(): string { return 'minimax-h3-video'; }
    public function inspect(WorkflowGraph $g,string $action): ?array {
        if (!in_array($action,['generate','edit'],true)) return null;
        $cond=V::node($g,'MiniMaxH3ImageToVideo'); $create=V::output($g);
        if (!$cond || !$create || !is_string(V::input($cond,'prompt'))) return null;
        // Optional reference input must not be mistaken for text-to-video.
        if ($action==='generate') foreach ($cond[1]['inputs'] as $k=>$v) if (preg_match('/^(start_image|first_frame|last_frame|image|images\.)/',$k) && $g->isLink($v)) return null;
        $fast=AdapterSupport::unetNameContains($g,'fasth3');
        if (!$fast && !AdapterSupport::unetNameContains($g,'minimax_h3')) return null;
        $pika=(bool)$g->first(fn($id,$n)=>$n['class_type']==='LoraLoaderModelOnly' && str_contains(strtolower((string)($n['inputs']['lora_name']??'')),'pika_h3_flex'));
        $sampler=V::unique($g,fn($id,$n)=>$n['class_type']==='SamplerCustomAdvanced' && $g->isLink($n['inputs']['latent_image']??null) && (string)$n['inputs']['latent_image'][0]===$cond[0]);
        if (!$sampler) return null;
        $noise=$g->linkedNode(V::input($sampler,'noise'));
        $math=$g->linkedNode(V::input($cond,'length'));
        if (!$noise || $noise[1]['class_type']!=='RandomNoise'||!V::literal($noise,'noise_seed')||!$math||$math[1]['class_type']!=='ComfyMathExpression') return null;
        $expr=preg_replace('/\s+/','',(string)V::input($math,'expression'));
        if ($expr!=='max(5,round(a*24))+(5-(max(5,round(a*24))%17))%17' || (float)V::input($create,'fps')!==24.0) return null;
        $duration=V::numericBinding($g,'duration',$math,'values.a','float'); if (!$duration) return null;
        $b=[V::binding('prompt',$cond,'prompt','string'),V::binding('seed',$noise,'noise_seed','int'),$duration];
        // Trace the resolution selector through the optional Pika rounding graph.
        $res=[];
        foreach (['width','height'] as $key) {
            $link=V::input($cond,$key);
            if (!is_scalar($link)&&!$g->isLink($link)) return null;
            if ($action==='generate' || is_numeric($link)) $b[]=V::binding($key,$cond,$key,'int');
            $r=$g->upstreamFirst($link,fn($id,$n)=>$n['class_type']==='ResolutionSelector');
            if ($r) $res[$key]=$r;
        }
        if (isset($res['width'],$res['height'])&&$res['width'][0]===$res['height'][0] && V::literal($res['width'],'aspect_ratio')&&V::literal($res['width'],'megapixels')) {
            $b[]=V::binding('aspect_ratio',$res['width'],'aspect_ratio','string');
            $b[]=V::binding('megapixels',$res['width'],'megapixels','float');
        }
        return ['id'=>$fast?'fastvideo-fasth3':($pika?'pika-h3-flex':$this->id()),'bindings'=>$b,'dimension_multiple'=>32,
            'fixed_fps'=>24,'timing'=>'h3-17n5','skip_generic_params'=>$action==='edit'?['fps','negative_prompt']:['fps','aspect_ratio','megapixels','negative_prompt'],
            'warnings'=>['H3 workflow uses 24 FPS and its original 17n+5 frame alignment. Audio, sampling and LoRA switches remain unchanged.']];
    }
}
