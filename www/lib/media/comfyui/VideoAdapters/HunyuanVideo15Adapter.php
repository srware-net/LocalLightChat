<?php
declare(strict_types=1);
namespace LLC\Media\ComfyUI\VideoAdapters;

use LLC\Media\ComfyUI\WorkflowGraph;
use LLC\Media\ComfyUI\Adapters\AdapterInterface;
use LLC\Media\ComfyUI\VideoAdapters\VideoAdapterSupport as V;

final class HunyuanVideo15Adapter implements AdapterInterface {
    public function id(): string { return 'hunyuan-video-1.5'; }
    public function inspect(WorkflowGraph $g,string $action): ?array {
        if (!in_array($action,['generate','edit'],true)) return null;
        $latent=V::node($g,$action==='edit'?'HunyuanVideo15ImageToVideo':'EmptyHunyuanVideo15Latent');$create=V::output($g);
        if (!$latent||!$create) return null;
        $sampler=V::unique($g,fn($id,$n)=>$n['class_type']==='SamplerCustomAdvanced' && (string)($n['inputs']['latent_image'][0]??'')===$latent[0]);
        if (!$sampler) return null;
        $guider=$g->linkedNode(V::input($sampler,'guider'));$noise=$g->linkedNode(V::input($sampler,'noise'));
        if (!$guider||$guider[1]['class_type']!=='CFGGuider'||!$noise||$noise[1]['class_type']!=='RandomNoise'||!V::literal($noise,'noise_seed')) return null;
        $condition=$action==='edit'?$latent:$guider;
        $prompt=V::promptBinding($g,$condition,'positive','prompt');$b=V::directLatentBindings($g,$latent,$create);
        if (!$prompt||!$b) return null;
        $b[]=$prompt;$b[]=V::binding('seed',$noise,'noise_seed','int');
        $neg=V::promptBinding($g,$condition,'negative','negative_prompt');if ($neg) $b[]=$neg;
        return ['id'=>\LLC\Media\ComfyUI\Adapters\AdapterSupport::unetNameContains($g,'capybara')?'capybara':$this->id(),'bindings'=>$b,'dimension_multiple'=>16,'timing'=>'direct-4n1','skip_generic_params'=>['aspect_ratio','megapixels','negative_prompt']];
    }
}
