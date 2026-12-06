<?php
declare(strict_types=1);
namespace LLC\Media\ComfyUI\VideoAdapters;

use LLC\Media\ComfyUI\WorkflowGraph;
use LLC\Media\ComfyUI\Adapters\AdapterInterface;
use LLC\Media\ComfyUI\Adapters\AdapterSupport;
use LLC\Media\ComfyUI\VideoAdapters\VideoAdapterSupport as V;

final class Wan22VideoAdapter implements AdapterInterface {
    public function id(): string { return 'wan-2.2'; }
    public function inspect(WorkflowGraph $g,string $action): ?array {
        if (!in_array($action,['generate','edit'],true)||!AdapterSupport::unetNameContains($g,'wan2.2')) return null;
        $create=V::output($g); if (!$create) return null;
        $latent=V::node($g,'Wan22ImageToVideoLatent');
        if ($latent) {
            if ($action==='generate' && $g->isLink(V::input($latent,'start_image'))) return null;
            $sampler=V::unique($g,fn($id,$n)=>$n['class_type']==='KSampler' && (string)($n['inputs']['latent_image'][0]??'')===$latent[0]);
            $b=V::directLatentBindings($g,$latent,$create);
            if (!$sampler||!$b) return null;
            $id='wan-2.2-5b';$multiple=32;$timing='direct-4n1';$seedKey='seed';
        } else {
            $latent=V::node($g,$action==='edit'?'WanImageToVideo':'EmptyHunyuanLatentVideo'); if (!$latent) return null;
            // High-noise stage is selected by the real initial latent edge and add_noise.
            $sampler=V::unique($g,fn($id,$n)=>$n['class_type']==='KSamplerAdvanced' && ($n['inputs']['add_noise']??'')==='enable' && (string)($n['inputs']['latent_image'][0]??'')===$latent[0]);
            if (!$sampler) return null;
            $math=$g->linkedNode(V::input($latent,'length'));
            if (!$math||$math[1]['class_type']!=='ComfyMathExpression'||!in_array(preg_replace('/\s+/','',(string)V::input($math,'expression')),['floor(a*b)+1','floor(a*b+1)'],true)) return null;
            $duration=V::numericBinding($g,'duration',$math,'values.a','float');
            $fps=V::numericBinding($g,'fps',$math,'values.b','int');
            $videoFps=V::numericBinding($g,'fps',$create,'fps','int');
            if (!$duration||!$fps||!$videoFps||$fps['selector']['id']!==$videoFps['selector']['id']||$fps['path']!==$videoFps['path']) return null;
            $b=[$duration,$fps];
            foreach (['width','height'] as $key) { $x=V::numericBinding($g,$key,$latent,$key);if (!$x) return null;$b[]=$x; }
            $id='wan-2.2-14b';$multiple=16;$timing='formula-4n1';$seedKey='noise_seed';
        }
        $condition=$action==='edit' && $latent[1]['class_type']==='WanImageToVideo'?$latent:$sampler;
        $prompt=V::promptBinding($g,$condition,'positive','prompt'); if (!$prompt||!V::literal($sampler,$seedKey)) return null;
        $b[]=$prompt;$b[]=V::binding('seed',$sampler,$seedKey,'int');
        $neg=V::promptBinding($g,$condition,'negative','negative_prompt');if ($neg) $b[]=$neg;
        return ['id'=>$id,'bindings'=>$b,'dimension_multiple'=>$multiple,'timing'=>$timing,'skip_generic_params'=>['aspect_ratio','megapixels','negative_prompt']];
    }
}
