<?php
declare(strict_types=1);
namespace LLC\Media\ComfyUI;

/** Video profile configuration and execution; model-specific graph knowledge lives in VideoAdapters. */
final class VideoWorkflow {
    public const RATIOS=['1:1'=>'1:1 (Square)','4:3'=>'4:3 (Standard)','3:2'=>'3:2 (Photo)','16:9'=>'16:9 (Widescreen)','3:4'=>'3:4 (Portrait Standard)','2:3'=>'2:3 (Portrait Photo)','9:16'=>'9:16 (Portrait Widescreen)'];
    private const CASTS=['prompt'=>'string','negative_prompt'=>'string','fps'=>'int','duration'=>'int','width'=>'int','height'=>'int','aspect_ratio'=>'string','megapixels'=>'float','seed'=>'int','input_image'=>'string','input_image_2'=>'string'];
    public static function defaults(): array {
        return ['url'=>'','timeout'=>1800,'active'=>'default','profiles'=>[['id'=>'default','name'=>'ComfyUI','url'=>'','timeout'=>1800,'workflow'=>null,'bindings'=>[],'defaults'=>[],'apply_defaults'=>false]]];
    }
    public static function inspect(array $w,string $mode='t2v'): array { return (new VideoWorkflowAnalyzer())->analyze($w,$mode); }
    private static function number($v,float $min,float $max,string $name,bool $integer=true) {
        if (!is_numeric($v)||!is_finite((float)$v)||$v<$min||$v>$max||($integer&&(float)$v!==floor((float)$v))) throw new \RuntimeException('Invalid '.$name.' ('.$min.'–'.$max.').');
        return $integer?(int)$v:(float)$v;
    }
    private static function url($value): string {
        $url=rtrim(trim((string)$value),'/');
        if ($url!=='' && (!filter_var($url,FILTER_VALIDATE_URL)||!in_array(strtolower((string)parse_url($url,PHP_URL_SCHEME)),['http','https'],true)||parse_url($url,PHP_URL_USER)!==null||parse_url($url,PHP_URL_QUERY)!==null||parse_url($url,PHP_URL_FRAGMENT)!==null)) throw new \RuntimeException('Enter a valid HTTP(S) ComfyUI server URL, without credentials, query or fragment.');
        return $url;
    }
    /** Resolve manual or detected selectors, validate targets, and pin the binding to the actual node. */
    public static function normalizeBindings(array $w,array $bindings): array {
        if (!array_is_list($bindings)||count($bindings)>100) throw new \RuntimeException('Bindings JSON must be an array (maximum 100 bindings).');
        $g=new WorkflowGraph($w);$out=[];$targets=[];
        foreach ($bindings as $b) {
            if (!is_array($b)||!isset(self::CASTS[$b['param']??''])||!is_array($b['selector']??null)) throw new \RuntimeException('Invalid video binding parameter or selector.');
            $param=$b['param'];$path=$b['path']??null;
            if (is_string($path)&&str_starts_with($path,'inputs.')) $path=['inputs',substr($path,7)];
            if (!is_array($path)||count($path)!==2||($path[0]??null)!=='inputs'||!is_string($path[1]??null)||$path[1]==='') throw new \RuntimeException('Binding path must target an existing node input.');
            $matches=$g->all(fn($id,$n)=>$g->selectorMatch($id,$n,$b['selector']) && array_key_exists($path[1],$n['inputs']??[]));
            if (count($matches)!==1) throw new \RuntimeException('Binding '.$param.' must match exactly one existing node input.');
            [$id,$n]=$matches[0];$key=$id.':'.$path[1];
            if (in_array($param,['input_image','input_image_2'],true) && ($n['class_type']!=='LoadImage'||$path[1]!=='image'||!is_string($n['inputs']['image']))) throw new \RuntimeException('Video image bindings must target LoadImage.image.');
            if (isset($targets[$key])) throw new \RuntimeException('Multiple bindings target the same node input: '.$key);
            $targets[$key]=true;
            $out[]=['param'=>$param,'selector'=>['id'=>(string)$id,'class_type'=>$n['class_type'],'has_inputs'=>[$path[1]]],'path'=>$path,'cast'=>($param==='duration' && $n['class_type']==='PrimitiveFloat')?'float':self::CASTS[$param]];
        }
        return $out;
    }
    public static function effectivePlan(array $w,array $manual=[],string $mode='t2v'): array {
        $plan=self::inspect($w,$mode);
        if ($manual) {
            $detected=self::normalizeBindings($w,$plan['bindings']);
            $plan['bindings']=self::normalizeBindings($w,$manual);$plan['manual']=true;
            // Auto-detected duration maps seconds to a frame-count input.
            // Manual bindings for that same input retain this interpretation.
            if ($plan['timing']==='direct-4n1') {
                $byParam=static fn(array $bindings,string $param): array=>array_values(array_filter($bindings,fn($b)=>$b['param']===$param));
                $manualDuration=$byParam($plan['bindings'],'duration');
                if ($manualDuration!==$byParam($detected,'duration')) {
                    $plan['timing']=null;
                    if ($manualDuration) $plan['warnings'][]='Manual duration binding differs from auto-detection; check its units.';
                } elseif (!$byParam($plan['bindings'],'fps')) {
                    $plan['timing_fps_binding']=$byParam($detected,'fps')[0]??null;
                }
            }
            $plan['warnings']=array_values(array_filter($plan['warnings'],fn($v)=>!str_starts_with($v,'No unambiguous prompt binding')));
            if (!in_array('prompt',array_column($plan['bindings'],'param'),true)) $plan['warnings'][]='Manual bindings require a prompt binding before this profile can be used.';
        }
        else $plan['bindings']=self::normalizeBindings($w,$plan['bindings']);
        $imageBindings=array_values(array_filter($plan['bindings'],fn($b)=>in_array($b['param'],['input_image','input_image_2'],true)));
        $imageParams=array_column($imageBindings,'param');sort($imageParams);
        $nodes=array_map('strval',$plan['image_nodes']??[]);sort($nodes);
        $bound=array_map(fn($b)=>(string)$b['selector']['id'],$imageBindings);sort($bound);
        $expected=count($nodes)===1?['input_image']:['input_image','input_image_2'];
        $plan['image_ready']=$mode==='i2v' && count($nodes)<=2 && $nodes===$bound && $imageParams===$expected;
        $plan['image_count']=$plan['image_ready']?count($nodes):0;
        if ($mode==='t2v' && $imageBindings) throw new \RuntimeException('Text-to-video does not accept image bindings.');
        if ($mode==='i2v' && !$plan['image_ready']) $plan['warnings'][]='All connected source images must be bound exactly once (maximum two).';
        // Known first/last frame bindings may not be reversed by a stale manual plan.
        if ($mode==='i2v' && $manual && $plan['image_ready']) {
            foreach ($detected as $b) if (in_array($b['param'],['input_image','input_image_2'],true) && !in_array($b,$imageBindings,true)) throw new \RuntimeException('Manual image bindings conflict with detected first/last frame roles.');
        }
        return $plan;
    }
    public static function values(array $w,array $plan): array {
        $out=[];foreach ($plan['bindings'] as $b) {
            $v=$w[$b['selector']['id']]['inputs'][$b['path'][1]]??null;
            if (is_scalar($v)&&!array_key_exists($b['param'],$out)) $out[$b['param']]=$v;
        }
        if (isset($plan['fixed_fps'])) $out['fps']=$plan['fixed_fps'];
        if (!isset($out['fps']) && isset($plan['timing_fps_binding'])) {
            $b=$plan['timing_fps_binding'];
            $v=$w[$b['selector']['id']]['inputs'][$b['path'][1]]??null;
            if (is_numeric($v)) $out['fps']=$v;
        }
        if (($plan['timing']??null)==='direct-4n1' && isset($out['duration'],$out['fps']) && $out['fps']>0) {
            $out['frames']=(int)$out['duration'];
            $out['duration']=($out['frames']-1)/$out['fps'];
        } elseif (isset($out['duration'],$out['fps'])) {
            if (($plan['timing']??null)==='h3-17n5') {
                // Match Python round() in ComfyMathExpression (ties to even).
                $n=max(5,(int)round($out['duration']*24,0,PHP_ROUND_HALF_EVEN));
                $out['frames']=$n+(5-$n%17+17)%17;
            } elseif (($plan['timing']??null)==='formula-4n1' || !empty($plan['ltx_timing'])) {
                $out['frames']=(int)floor($out['duration']*$out['fps'])+1;
            }
        }
        return $out;
    }
    public static function validateConfig(array $c,string $mode='t2v'): array {
        $profiles=$c['profiles']??null;
        if (!is_array($profiles)||!array_is_list($profiles)||count($profiles)>20) throw new \RuntimeException('Maximum 20 video workflow profiles.');
        if (!$profiles) return self::defaults();
        $out=[];$ids=[];
        foreach ($profiles as $p) {
            $id=(string)($p['id']??'');$name=trim((string)($p['name']??''));$w=$p['workflow']??null;
            if (!preg_match('/^[a-zA-Z0-9_-]{1,80}$/D',$id)||isset($ids[$id])||$name===''||strlen($name)>200||($w!==null&&!is_array($w))) throw new \RuntimeException('Invalid video profile.');
            $url=self::url($p['url']??$c['url']??'');$timeout=self::number($p['timeout']??$c['timeout']??1800,30,3600,'timeout');
            $manual=$p['bindings']??[];if (!is_array($manual)) throw new \RuntimeException('Invalid video bindings.');
            $defaults=$p['defaults']??[];if (!is_array($defaults)) throw new \RuntimeException('Invalid video defaults.');
            $defaults=self::normalizeParams($defaults,false); unset($defaults['prompt'],$defaults['negative_prompt'],$defaults['input_image'],$defaults['input_image_2']);
            $plan=null;
            if ($w) { $plan=self::effectivePlan($w,$manual,$mode);if ($manual) $manual=$plan['bindings']; }
            else { $w=null;$manual=[]; }
            $ids[$id]=true;$out[]=['id'=>$id,'name'=>$name,'url'=>$url,'timeout'=>$timeout,'workflow'=>$w,'bindings'=>$manual,'defaults'=>$defaults,'apply_defaults'=>!empty($p['apply_defaults']),'plan'=>$plan];
        }
        $active=(string)($c['active']??'');if (!isset($ids[$active])) throw new \RuntimeException('Choose an active video profile.');
        $p=self::active(['profiles'=>$out,'active'=>$active]);
        return ['url'=>$p['url'],'timeout'=>$p['timeout'],'active'=>$active,'profiles'=>$out];
    }
    public static function active(array $cfg): ?array { foreach ($cfg['profiles']??[] as $p) if (($p['id']??null)===($cfg['active']??null)) return $p;return null; }
    public static function ready(array $cfg,string $mode='t2v'): bool {
        $p=self::active($cfg);return !!($p && $p['url']!=='' && !empty($p['workflow']) && in_array('prompt',array_column($p['plan']['bindings']??[],'param'),true) && ($mode!=='i2v'||!empty($p['plan']['image_ready'])));
    }
    private static function normalizeParams(array $params,bool $requirePrompt=true): array {
        $p=[];foreach (self::CASTS as $k=>$cast) {
            if (!isset($params[$k])||($params[$k]===''&&$k!=='negative_prompt')) continue;
            $v=$params[$k];
            $p[$k]=match($k){
                'fps','duration'=>self::number($v,1,60,$k),
                'width','height'=>self::number($v,128,4096,$k),
                'megapixels'=>self::number($v,0.1,8,$k,false),
                'seed'=>self::number($v,-1,PHP_INT_MAX,$k),
                default=>is_string($v)?$v:throw new \RuntimeException('Invalid '.$k),
            };
        }
        if ($requirePrompt&&trim($p['prompt']??'')==='') throw new \RuntimeException('Video prompt is missing.');
        return $p;
    }
    public static function applyProfile(array $profile,array $args,string $mode='t2v'): array {
        $w=$profile['workflow']??null;if (!$w) throw new \RuntimeException('Paste a workflow JSON in Settings → Video.');
        $plan=self::effectivePlan($w,$profile['bindings']??[],$mode);
        if ($mode==='i2v') {
            if (!$plan['image_ready']) throw new \RuntimeException('Configure unambiguous source image bindings in Settings → Video → Image to Video.');
            foreach (array_slice(['input_image','input_image_2'],0,$plan['image_count']) as $key) if (!is_string($args[$key]??null)||trim($args[$key])==='') throw new \RuntimeException('Missing uploaded video source image: '.$key);
        }
        $supported=array_column($plan['bindings'],'param');
        $defaults=!empty($profile['apply_defaults'])?array_intersect_key($profile['defaults']??[],array_flip($supported)):[];
        // Explicit resolution requests take precedence over the alternate profile defaults.
        if (isset($args['width'])||isset($args['height'])) unset($defaults['aspect_ratio'],$defaults['megapixels']);
        if (isset($args['aspect_ratio'])||isset($args['megapixels'])) unset($defaults['width'],$defaults['height']);
        unset($defaults['input_image'],$defaults['input_image_2']);
        $p=self::normalizeParams(array_replace($defaults,$args));
        if (isset($plan['fixed_fps'],$p['fps'])) {
            if ($p['fps']!==$plan['fixed_fps']) throw new \RuntimeException('This workflow uses fixed '.$plan['fixed_fps'].' FPS for video and audio timing.');
            if (!in_array('fps',$supported,true)) unset($p['fps']);
        }
        foreach ($p as $k=>$v) if (!in_array($k,$supported,true)) throw new \RuntimeException('The active video profile has no '.$k.' binding. Configure it under Settings → Video.');
        if (isset($p['width']) xor isset($p['height'])) throw new \RuntimeException('Provide both width and height.');
        if (isset($p['width'])&&(isset($p['aspect_ratio'])||isset($p['megapixels']))) throw new \RuntimeException('Use either dimensions or aspect ratio/megapixels, not both.');
        $existing=self::values($w,$plan);
        if ($plan['ltx_timing']) {
            $fps=$p['fps']??$existing['fps']??null;$dur=$p['duration']??$existing['duration']??null;
            if ($fps!==null&&$dur!==null&&((int)$fps*(int)$dur)%8!==0) throw new \RuntimeException('LTX 2.5 requires duration × FPS to be divisible by 8 (the workflow adds one frame).');
        }
        if (($plan['timing']??null)==='direct-4n1' && (isset($p['duration'])||isset($p['fps']))) {
            $fps=$p['fps']??$existing['fps']??null;$dur=$p['duration']??$existing['duration']??null;
            if (!$fps||!$dur) throw new \RuntimeException('Cannot resolve duration and FPS for this video workflow.');
            // Wan/Hunyuan latents accept 4n+1 frames. Keep the requested seconds
            // as close as possible; a FPS override preserves the nominal duration.
            $p['duration']=max(5,4*(int)round($dur*$fps/4)+1);
        }
        if (($plan['timing']??null)==='formula-4n1' && (isset($p['duration'])||isset($p['fps']))) {
            $fps=$p['fps']??$existing['fps']??null;$dur=$p['duration']??$existing['duration']??null;
            if ($fps!==null&&$dur!==null&&((int)floor($fps*$dur))%4!==0) throw new \RuntimeException('Wan 2.2 14B requires duration × FPS to be divisible by 4 (the workflow adds one frame).');
        }
        foreach (['width','height'] as $k) if (isset($p[$k])&&$p[$k]%$plan['dimension_multiple']!==0) throw new \RuntimeException('Dimensions must be multiples of '.$plan['dimension_multiple'].' for this workflow.');
        if (isset($p['aspect_ratio'])) {
            $r=$p['aspect_ratio'];if (!isset(self::RATIOS[$r])) throw new \RuntimeException('Unsupported aspect ratio.');
            if ($plan['ltx_timing'] || preg_match('/^\d+:\d+ \(/',(string)($existing['aspect_ratio']??''))) $p['aspect_ratio']=self::RATIOS[$r];
        }
        if (in_array('seed',$supported,true)&&($p['seed']??-1)<0) $p['seed']=random_int(0,2147483647);
        $w=BindingExecutor::apply($w,$plan['bindings'],$p);
        return ['workflow'=>$w,'plan'=>$plan,'values'=>self::values($w,$plan)];
    }
    public static function apply(array $w,array $args): array { return self::applyProfile(['workflow'=>$w],$args)['workflow']; }
}
