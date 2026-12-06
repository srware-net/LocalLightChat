<?php
declare(strict_types=1);
namespace LLC\Media\ComfyUI;

use LLC\Media\ComfyUI\Adapters\AdapterSupport;
use LLC\Media\ComfyUI\VideoAdapters\VideoAdapterRegistry;

/** Video-specific analysis with the same binding format and executor as Image. */
final class VideoWorkflowAnalyzer {
    public function __construct(private ?array $adapters = null) {}

    public function analyze(array $workflow, string $mode='t2v'): array {
        if (!$workflow || count($workflow)>1000 || isset($workflow['nodes'])) throw new \RuntimeException('Use ComfyUI API-format JSON (File → Export (API)).');
        foreach ($workflow as $id=>$n) {
            if (!is_array($n) || !is_string($n['class_type']??null) || !is_array($n['inputs']??null)) throw new \RuntimeException('Invalid API workflow node: '.$id);
        }
        $g=new WorkflowGraph($workflow);
        $outputs=$g->all(fn($id,$n)=>in_array($n['class_type'],['SaveVideo','VHS_VideoCombine'],true));
        if (!$outputs) throw new \RuntimeException('No SaveVideo or VHS_VideoCombine output found.');
        // Only analyze nodes feeding video outputs; ignore disconnected previews and branches.
        $queue=array_column($outputs,0); $reachable=[];
        while ($queue) {
            $id=(string)array_pop($queue); if (isset($reachable[$id])) continue;
            $n=$g->node($id); if (!$n) continue;
            $reachable[$id]=$n;
            foreach ($n['inputs'] as $v) if ($g->isLink($v)) $queue[]=$v[0];
        }
        $g=new WorkflowGraph($reachable);
        if (!in_array($mode,['t2v','i2v'],true)) throw new \RuntimeException('Invalid video mode.');
        if ($g->first(fn($id,$n)=>in_array($n['class_type'],['LoadVideo','VHS_LoadVideo','VHS_LoadVideoPath','VHS_LoadImages','VHS_LoadImagesPath','LoadAudio'],true))) throw new \RuntimeException('Input video/audio workflows are not supported.');
        $loaders=$g->all(fn($id,$n)=>$n['class_type']==='LoadImage');
        if ($mode==='t2v' && $loaders) throw new \RuntimeException('Image input found. Import this workflow under Video → Image to Video (text-to-video only profiles cannot use images).');
        if ($mode==='i2v' && !$loaders) throw new \RuntimeException('Image-to-video requires a connected LoadImage node.');
        // LTX combined workflows have a bypass for the reference image. Do not silently render T2V.
        if ($mode==='i2v') foreach ($g->all(fn($id,$n)=>$n['class_type']==='LTXVImgToVideoInplace') as $ref) {
            $bypass=$ref[1]['inputs']['bypass']??false;
            if ($g->isLink($bypass)) { $src=$g->linkedNode($bypass); $bypass=($src[1]['class_type']??'')==='PrimitiveBoolean'?($src[1]['inputs']['value']??null):null; }
            if ($bypass!==false) throw new \RuntimeException('Disable the LTX Switch to Text to Video (image bypass) before importing into Image to Video.');
        }
        $result=null; $warnings=[];
        foreach ($this->adapters ?? VideoAdapterRegistry::defaults() as $adapter) {
            try { $candidate=$adapter->inspect($g,$mode==='i2v'?'edit':'generate'); if (is_array($candidate) && !empty($candidate['bindings'])) { $result=$candidate; break; } }
            catch (\Throwable $e) { $warnings[]='Adapter '.$adapter->id().' could not analyze this workflow. Using generic detection.'; }
        }
        $generic=$this->generic($g);
        if ($mode==='i2v') $generic['bindings']=array_merge($generic['bindings'],\LLC\Media\ComfyUI\VideoAdapters\VideoAdapterSupport::imageBindings($g));
        $bindings=$result['bindings']??[];
        $claimed=array_merge(array_column($bindings,'param'),$result['skip_generic_params']??[]);
        $warnings=array_merge($warnings,$result['warnings']??[]);
        $targets=array_map([GenericGraphAnalysis::class,'key'],$bindings);
        // Timing is a unit contract: never mix a generic duration/FPS plan into an adapter's timing.
        if ($result) $claimed=array_merge($claimed,['duration','fps']);
        foreach ($generic['bindings'] as $binding) if (!in_array($binding['param'],$claimed,true) && !in_array(GenericGraphAnalysis::key($binding),$targets,true)) { $bindings[]=$binding; $claimed[]=$binding['param']; }
        if (!in_array('prompt',array_column($bindings,'param'),true)) $warnings[]='No unambiguous prompt binding found. Add a prompt binding manually before using this profile.';
        if (!$result) $warnings=array_merge($warnings,$generic['warnings'],['Generic detection: check the bindings before running. Unrecognized parameters remain unchanged.']);
        if ($mode==='i2v' && !in_array('input_image',array_column($bindings,'param'),true)) $warnings[]='No unambiguous source image binding. Set input_image (first frame) and input_image_2 (last frame, if applicable) manually.';
        $meta=$result??$generic;
        return ['detector'=>$result ? $result['id'].'+generic' : 'generic','bindings'=>$bindings,'warnings'=>$warnings,'dimension_multiple'=>$meta['dimension_multiple']??1,'ltx_timing'=>$meta['ltx_timing']??false,'timing'=>$meta['timing']??null,'fixed_fps'=>$meta['fixed_fps']??null,'mode'=>$mode,'image_nodes'=>array_column($loaders,0),'workflow_fingerprint'=>BindingPlan::fingerprint($workflow)];
    }

    private function generic(WorkflowGraph $g): array {
        $a=new GenericGraphAnalysis($g);$s=$a->primarySampler();$guider=$a->guider($s);
        $out=$a->prompts($guider,false);
        foreach ($a->sampling($s,$guider,false) as $b) if ($b['param']==='seed') $out[]=$b;
        $latent=$a->latent($s);
        $create=GenericGraphAnalysis::unique($a->nodesOf(['CreateVideo','VHS_VideoCombine']));
        $timing=null;$fixed=null;$ltx=false;$multiple=1;$warnings=[];
        if ($latent) {
            $c=$latent[1]['class_type'];
            $multiple=match($c) {'EmptyLTXVLatentVideo'=>32,'MiniMaxH3ImageToVideo','Wan22ImageToVideoLatent'=>32,'EmptyHunyuanLatentVideo','EmptyHunyuanVideo15Latent','HunyuanVideo15ImageToVideo','WanImageToVideo'=>16,default=>1};
            // Bind literal or identity-controlled sizes only; preserve linked math and dynamic resolution.
            // A known downstream upscaler makes initial latent dimensions different from final dimensions.
            $hasUpscale=(bool)$a->nodesOf(['LTXVLatentUpsampler','LatentUpscale','LatentUpscaleBy','ImageScale','ImageScaleBy','ImageUpscaleWithModel']);
            if (!$hasUpscale) foreach (['width','height'] as $k) if ($b=$a->scalar($k,$latent,$k,'int')) $out[]=$b;
            $res=[];
            foreach (['width','height'] as $k) {
                $r=[];foreach ($a->upstream(GenericGraphAnalysis::input($latent,$k)) as $id=>$n) if ($n['class_type']==='ResolutionSelector') $r[]=[(string)$id,$n];
                $res[$k]=GenericGraphAnalysis::unique($r);
            }
            if ($res['width'] && $res['height'] && $res['width'][0]===$res['height'][0]) {
                foreach (['aspect_ratio'=>'string','megapixels'=>'float'] as $k=>$cast) if ($b=$a->scalar($k,$res['width'],$k,$cast)) $out[]=$b;
            }
            // Image-derived dimensions: only bind the shared image resize's megapixels, not the computed width/height.
            $sizeSources=[];
            foreach (['width','height'] as $k) {
                $found=[];foreach ($a->upstream(GenericGraphAnalysis::input($latent,$k)) as $id=>$n) if ($n['class_type']==='ImageScaleToTotalPixels') $found[]=[(string)$id,$n];
                $sizeSources[$k]=GenericGraphAnalysis::unique($found);
            }
            if ($sizeSources['width'] && $sizeSources['height'] && $sizeSources['width'][0]===$sizeSources['height'][0] && ($b=$a->scalar('megapixels',$sizeSources['width'],'megapixels','float'))) $out[]=$b;
            if ($create) {
                $fpsKey=array_key_exists('fps',$create[1]['inputs'])?'fps':'frame_rate';
                $fps=$a->scalar('fps',$create,$fpsKey,'int');
                $length=GenericGraphAnalysis::input($latent,'length');$math=$g->isLink($length)?$g->linkedNode($length):null;
                $audio=isset($create[1]['inputs']['audio']);
                if ($math && $math[1]['class_type']==='ComfyMathExpression' && $length[1]===1) {
                    $expr=preg_replace('/\s+/','',(string)GenericGraphAnalysis::input($math,'expression'));
                    $duration=$a->scalar('duration',$math,'values.a','float');
                    if ($duration && $fps && $c==='MiniMaxH3ImageToVideo' && $expr==='max(5,round(a*24))+(5-(max(5,round(a*24))%17))%17' && in_array(GenericGraphAnalysis::input($create,$fpsKey),[24,24.0],true)) {
                        $timing='h3-17n5';$fixed=24;$out[]=$duration;
                    } elseif ($duration && $fps && in_array($expr,['a*b+1','floor(a*b)+1','floor(a*b+1)'],true)) {
                        $formulaFps=$a->scalar('fps',$math,'values.b','int');
                        $consistent=GenericGraphAnalysis::same($fps,$formulaFps);
                        if ($c==='EmptyLTXVLatentVideo') {
                            // Verify the exact shared frame and FPS sources in every LTX audio/conditioning node.
                            $audios=$a->nodesOf(['LTXVEmptyLatentAudio']);$conds=$a->nodesOf(['LTXVConditioning']);
                            if ($audio && !$audios) $consistent=false;
                            foreach ($audios as $r) if (!GenericGraphAnalysis::same($fps,$a->scalar('fps',$r,'frame_rate','int')) || GenericGraphAnalysis::input($r,'frames_number')!==$length) $consistent=false;
                            foreach ($conds as $r) if (!GenericGraphAnalysis::same($fps,$a->scalar('fps',$r,'frame_rate','int'))) $consistent=false;
                            if ($consistent && $expr==='a*b+1') { $ltx=true;$out[]=$duration;$out[]=$fps; }
                        } elseif (!$audio && in_array($c,['EmptyHunyuanLatentVideo','EmptyHunyuanVideo15Latent','Wan22ImageToVideoLatent','WanImageToVideo','HunyuanVideo15ImageToVideo'],true) && $consistent) {
                            $timing='formula-4n1';$out[]=$duration;$out[]=$fps;
                        }
                    }
                } elseif (!$audio && $fps && in_array($c,['EmptyHunyuanLatentVideo','EmptyHunyuanVideo15Latent','Wan22ImageToVideoLatent','WanImageToVideo','HunyuanVideo15ImageToVideo'],true)) {
                    if ($duration=$a->scalar('duration',$latent,'length','int')) { $timing='direct-4n1';$out[]=$duration;$out[]=$fps; }
                }
            }
        }
        if (!$timing && !$ltx) $warnings[]='Video timing could not be verified. FPS and duration are left unchanged; check the frame formula before adding manual bindings.';
        return ['bindings'=>GenericGraphAnalysis::withoutConflicts($out),'timing'=>$timing,'fixed_fps'=>$fixed,'ltx_timing'=>$ltx,'dimension_multiple'=>$multiple,'warnings'=>$warnings];
    }
}
