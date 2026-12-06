<?php
declare(strict_types=1);
namespace LLC\Media\ComfyUI\Adapters;

use LLC\Media\ComfyUI\WorkflowGraph;

/** MiniMax H3 native image conditioning: keep the optional prompt enhancer intact. */
final class MiniMaxH3ImageAdapter implements AdapterInterface {
    public function id(): string { return 'minimax-h3-image'; }
    public function inspect(WorkflowGraph $g,string $action): ?array {
        $matches=$g->all(fn($id,$n)=>$n['class_type']==='MiniMaxH3ImageConditioning');
        if (count($matches)!==1) return null;
        $cond=$matches[0];$in=$cond[1]['inputs'];
        $samplers=$g->all(fn($id,$n)=>$n['class_type']==='KSampler' && (string)($n['inputs']['positive'][0]??'')===$cond[0]);
        if (count($samplers)!==1) return null;
        $sampler=$samplers[0];
        $images=[];
        foreach ($in as $k=>$v) if (preg_match('/^images\.image_?(\d+)$/',$k,$m)&&$g->isLink($v)) $images[(int)$m[1]]=$v;
        ksort($images);
        if (($action==='edit')!==!empty($images) || count($images)>2) return null;
        $p=$in['prompt']??null;
        if (is_string($p)) $prompt=AdapterSupport::nodeBinding('prompt',$cond,'prompt','string');
        else {
            // Follow only the prompt input. For PE, the false branch is the raw
            // user text; the true branch processes the same text through the LLM.
            $src=$g->isLink($p)?$g->linkedNode($p):null;
            if ($src&&$src[1]['class_type']==='PreviewAny') $src=$g->linkedNode($src[1]['inputs']['source']??null);
            if ($src&&$src[1]['class_type']==='ComfySwitchNode') {
                $switch=$src;
                $src=$g->linkedNode($switch[1]['inputs']['on_false']??null);
                if (!$src||!$g->upstreamFirst($switch[1]['inputs']['on_true']??null,fn($id,$n)=>$id===$src[0])) return null;
            }
            if (!$src||!in_array($src[1]['class_type'],['PrimitiveStringMultiline','PrimitiveString'],true)||!is_string($src[1]['inputs']['value']??null)) return null;
            $prompt=AdapterSupport::nodeBinding('prompt',$src,'value','string');
        }
        $b=[$prompt];
        foreach (['seed'=>'seed','steps'=>'steps','guidance'=>'cfg'] as $param=>$key) {
            if (is_numeric($sampler[1]['inputs'][$key]??null)) $b[]=AdapterSupport::nodeBinding($param,$sampler,$key,$param==='guidance'?'float':'int');
        }
        $seen=[];
        foreach (array_values($images) as $i=>$link) {
            $image=AdapterSupport::imageBindingFromLink($g,$i===0?'input_image':'input_image_2',$link,true);
            if (!$image||isset($seen[$image['selector']['id']])) return null;
            $seen[$image['selector']['id']]=true;$b[]=$image;
        }
        // In the supplied editing graph GetImageSize is fed by the resized
        // reference image. Preserve that geometry, and bind only its pixel limit.
        if ($action==='edit' && count($images)===1) {
            $scale=$g->upstreamFirst(reset($images),fn($id,$n)=>$n['class_type']==='ResizeImageMaskNode'&&($n['inputs']['resize_type']??'')==='scale total pixels'&&is_numeric($n['inputs']['resize_type.megapixels']??null));
            if ($scale) $b[]=AdapterSupport::nodeBinding('megapixels',$scale,'resize_type.megapixels','float');
        }
        foreach (['width','height'] as $key) {
            if (is_numeric($in[$key]??null)) $b[]=AdapterSupport::nodeBinding($key,$cond,$key,'int');
            elseif ($action==='generate' && $g->isLink($in[$key]??null)) {
                $src=$g->linkedNode($in[$key]);
                if ($src&&$src[1]['class_type']==='PrimitiveInt'&&is_numeric($src[1]['inputs']['value']??null)) $b[]=AdapterSupport::nodeBinding($key,$src,'value','int');
            }
        }
        return ['id'=>$this->id().'-'.$action,'bindings'=>$b,'flags'=>[
            'skip_generic_prompt'=>true,'skip_generic_images'=>true,'skip_generic_seed_steps'=>true,
            'skip_generic_guidance'=>true,'skip_generic_size'=>true,'skip_generic_batch'=>true,'skip_generic_megapixels'=>true,
        ]];
    }
}
