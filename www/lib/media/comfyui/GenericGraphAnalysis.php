<?php
declare(strict_types=1);
namespace LLC\Media\ComfyUI;

use LLC\Media\ComfyUI\Adapters\AdapterSupport;

/** Shared, conservative graph tracing for generic media bindings. No model-name or node-ID assumptions. */
final class GenericGraphAnalysis {
    public function __construct(public readonly WorkflowGraph $graph) {}
    public static function unique(array $items): ?array { return count($items)===1 ? reset($items) : null; }
    public static function input(array $ref,string $key) { return $ref[1]['inputs'][$key]??null; }
    public static function key(array $binding): string { return json_encode([$binding['selector']['id']??null,$binding['path']??null]); }
    public static function same(?array $a,?array $b): bool { return $a!==null && $b!==null && self::key($a)===self::key($b); }
    public function nodesOf(array $classes): array { return $this->graph->all(fn($id,$n)=>in_array($n['class_type']??'', $classes,true)); }
    public function upstream($link): array {
        $g=$this->graph; if (!$g->isLink($link)) return [];
        $queue=[(string)$link[0]]; $seen=[];
        while ($queue) {
            $id=(string)array_pop($queue); if (isset($seen[$id])) continue;
            $n=$g->node($id); if (!$n) continue;
            $seen[$id]=$n;
            foreach ($n['inputs']??[] as $v) if ($g->isLink($v)) $queue[]=(string)$v[0];
        }
        return $seen;
    }
    public static function outputGraph(WorkflowGraph $g,array $classes): WorkflowGraph {
        $a=new self($g);$nodes=[];
        foreach ($a->nodesOf($classes) as $r) $nodes += $a->upstream([$r[0],0]);
        return $nodes ? new WorkflowGraph($nodes) : $g;
    }
    private static function isSampler(array $n): bool {
        return in_array($n['class_type']??'', ['KSampler','KSamplerAdvanced','SamplerCustom','SamplerCustomAdvanced'],true);
    }
    /** Identify the initial sampler, not a later refinement or upscale sampler. */
    public function primarySampler(): ?array {
        $roots=[];
        foreach ($this->graph->all(fn($id,$n)=>self::isSampler($n)) as $r) {
            $prior=false;
            foreach ($this->upstream(self::input($r,'latent_image')) as $id=>$n) {
                if ((string)$id===$r[0] || self::isSampler($n)) { $prior=true; break; }
            }
            if (!$prior) $roots[]=$r;
        }
        return self::unique($roots);
    }
    public function guider(?array $sampler): ?array {
        if (!$sampler) return null;
        $r=$this->graph->linkedNode(self::input($sampler,'guider'));
        return $r && in_array($r[1]['class_type'],['CFGGuider','BasicGuider','DualCFGGuider','LTXVDualCFGGuider'],true) ? $r : $sampler;
    }
    /** Trace only known identity sources. Never replace a connected input or evaluate arbitrary expressions. */
    public function scalar(string $param,array $r,string $key,string $cast,array $seen=[]): ?array {
        $v=self::input($r,$key);$tag=$r[0].'|'.$key;
        if (isset($seen[$tag])||count($seen)>=32) return null;
        $seen[$tag]=true;
        if ($cast==='string' ? is_string($v) : (is_int($v)||is_float($v))) {
            if ($cast==='int' && is_float($v) && floor($v)!==$v) return null;
            return AdapterSupport::nodeBinding($param,$r,$key,$cast);
        }
        if (!$this->graph->isLink($v)) return null;
        $src=$this->graph->linkedNode($v); if (!$src) return null;
        $c=$src[1]['class_type'];
        if ($v[1]===0 && in_array($c,$cast==='string'?['PrimitiveString','PrimitiveStringMultiline']:['PrimitiveInt','PrimitiveFloat'],true)) return $this->scalar($param,$src,'value',$cast,$seen);
        if ($cast!=='string' && $v[1]<=1 && $c==='ComfyMathExpression' && trim((string)self::input($src,'expression'))==='a') return $this->scalar($param,$src,'values.a',$cast,$seen);
        if ($v[1]===0 && $c==='Reroute') return $this->scalar($param,$src,'input',$cast,$seen);
        return null;
    }
    private function promptSource(string $param,array $r,string $key,array $seen=[]): ?array {
        $v=self::input($r,$key);$tag=$r[0].'|'.$key;
        if (isset($seen[$tag])||count($seen)>=32) return null;
        $seen[$tag]=true;
        if (is_string($v)) {
            $title=strtolower($this->graph->title($r[1]));
            if (preg_match('/\b(system|task|template)[ _-]*prompt\b/',$title)) return null;
            return AdapterSupport::nodeBinding($param,$r,$key,'string');
        }
        if (!$this->graph->isLink($v)||$v[1]!==0) return null;
        $s=$this->graph->linkedNode($v);if (!$s) return null;
        switch ($s[1]['class_type']) {
            case 'PrimitiveString': case 'PrimitiveStringMultiline': return $this->promptSource($param,$s,'value',$seen);
            case 'PreviewAny': return $this->promptSource($param,$s,'source',$seen);
            case 'Reroute': return $this->promptSource($param,$s,'input',$seen);
            case 'TextGenerateV2': case 'TextGenerateLTX2Prompt': case 'TextGenerate':
                // Literal enhancer instructions may be templates, not user prompts.
                $source=$this->graph->isLink(self::input($s,'prompt'))?$this->graph->linkedNode(self::input($s,'prompt')):null;
                if (!$source) return null;
                if (in_array($source[1]['class_type'],['PrimitiveString','PrimitiveStringMultiline'],true) && !preg_match('/\b(?:user[ _-]*)?(?:positive[ _-]*)?prompt\b/i',$this->graph->title($source[1]))) return null;
                return $this->promptSource($param,$s,'prompt',$seen);
            case 'JsonExtractString':
                if (in_array(self::input($s,'key'),['expanded_caption','prompt','caption'],true)) return $this->promptSource($param,$s,'json_string',$seen);
                return null;
            case 'StringReplace':
                $find=self::input($s,'find');
                if (is_string($find)&&preg_match('/^\{(?:input[ _]text|user[ _]prompt|prompt|instruction)\}$/i',$find)) return $this->promptSource($param,$s,'replace',$seen);
                return null;
            case 'ComfySwitchNode':
                $a=$this->promptSource($param,$s,'on_false',$seen);$b=$this->promptSource($param,$s,'on_true',$seen);
                // Both branches must use the same raw prompt; do not bind just the currently active branch.
                return self::same($a,$b)?$a:null;
        }
        return null;
    }
    /** Follow the role edge through known conditioning wrappers, respecting output ports. */
    private function conditioning($link,string $role,array $seen=[]): ?array {
        if (!$this->graph->isLink($link)) return null;
        $r=$this->graph->linkedNode($link); if (!$r || isset($seen[$r[0]]) || count($seen)>=32) return null;
        $seen[$r[0]]=true;$c=$r[1]['class_type'];
        if ($c==='LTXVConditioning' || $c==='InstructPixToPixConditioning' || $c==='WanImageToVideo' || in_array($c,['HunyuanVideoImageToVideo','HunyuanVideo15ImageToVideo'],true)) {
            if ($link[1]!==($role==='negative'?1:0)) return null;
            return $this->conditioning(self::input($r,$role),$role,$seen);
        }
        if ($c==='ConditioningZeroOut') return null;
        if (in_array($c,['FluxGuidance','ConditioningSetTimestepRange','ConditioningSetArea','ConditioningSetMask','ConditioningSetAreaPercentage'],true)) return $this->conditioning(self::input($r,'conditioning'),$role,$seen);
        if ($link[1]===0 && (str_starts_with($c,'CLIPTextEncode') || str_starts_with($c,'TextEncode') || str_contains($c,'Conditioning') || $c==='MiniMaxH3ImageToVideo')) {
            if (array_key_exists('text',$r[1]['inputs'])||array_key_exists('prompt',$r[1]['inputs'])||$c==='CLIPTextEncodeFlux') return $r;
        }
        return null;
    }
    public function roleNode(?array $guider,string $role): ?array {
        if (!$guider) return null;
        $v=self::input($guider,$role);
        if ($role==='positive' && $v===null) $v=self::input($guider,'conditioning');
        return $this->conditioning($v,$role);
    }
    public function prompts(?array $guider,bool $image): array {
        $out=[];$pos=$this->roleNode($guider,'positive');$neg=$this->roleNode($guider,'negative');
        if ($pos && (!$neg || $pos[0]!==$neg[0])) {
            if ($image && $pos[1]['class_type']==='CLIPTextEncodeFlux') {
                $clip=$this->promptSource('prompt_clip_l',$pos,'clip_l');$t5=$this->promptSource('prompt_t5xxl',$pos,'t5xxl');
                if (self::same($clip,$t5)) { $clip['param']='prompt';$out[]=$clip; }
                else { if ($clip) $out[]=$clip; if ($t5) $out[]=$t5; }
            } else {
                $key=array_key_exists('prompt',$pos[1]['inputs'])?'prompt':'text';
                if ($b=$this->promptSource('prompt',$pos,$key)) $out[]=$b;
            }
            if (array_key_exists('negative_prompt',$pos[1]['inputs']) && ($b=$this->promptSource('negative_prompt',$pos,'negative_prompt'))) $out[]=$b;
        }
        if ($neg && (!$pos || $pos[0]!==$neg[0])) {
            $key=array_key_exists('prompt',$neg[1]['inputs'])?'prompt':'text';
            if ($b=$this->promptSource('negative_prompt',$neg,$key)) $out[]=$b;
        }
        // Legacy graphs without a recognized sampler: only explicit, unique role titles.
        if (!$guider && !$this->graph->first(fn($id,$n)=>self::isSampler($n))) {
            foreach (['prompt'=>'positive','negative_prompt'=>'negative'] as $param=>$role) {
                $r=self::unique($this->graph->all(fn($id,$n)=>$n['class_type']==='CLIPTextEncode' && str_contains(strtolower($this->graph->title($n)),$role)));
                if ($r && ($b=$this->promptSource($param,$r,'text'))) $out[]=$b;
            }
        }
        // A shared positive/negative literal cannot be safely edited independently.
        return self::withoutConflicts($out);
    }
    public function sampling(?array $s,?array $guider,bool $cfg): array {
        if (!$s) return [];
        $out=[];$c=$s[1]['class_type'];
        if (!($c==='KSamplerAdvanced' && self::input($s,'add_noise')!=='enable')) {
            $n=$this->graph->linkedNode(self::input($s,'noise'));
            if ($n && $n[1]['class_type']==='RandomNoise') $b=$this->scalar('seed',$n,'noise_seed','int');
            else $b=$this->scalar('seed',$s,$c==='KSamplerAdvanced'?'noise_seed':'seed','int');
            if ($b) $out[]=$b;
        }
        $scheduler=$this->graph->linkedNode(self::input($s,'sigmas'));
        $stepNode=$scheduler && str_contains(strtolower($scheduler[1]['class_type']),'scheduler')?$scheduler:$s;
        if ($b=$this->scalar('steps',$stepNode,'steps','int')) $out[]=$b;
        $positive=$this->roleNode($guider,'positive');
        $guide=null;
        if ($positive) $guide=$this->scalar('guidance',$positive,'guidance','float');
        if (!$guide && $guider) {
            $flux=$this->graph->linkedNode(self::input($guider,'conditioning')??self::input($guider,'positive'));
            if ($flux && $flux[1]['class_type']==='FluxGuidance') $guide=$this->scalar('guidance',$flux,'guidance','float');
        }
        if (!$guide && $cfg && $guider) $guide=$this->scalar('guidance',$guider,'cfg','float');
        if ($guide) $out[]=$guide;
        return $out;
    }
    /** The initial latent owns size, not arbitrary width/height fields on downstream nodes. */
    public function latent(?array $s): ?array {
        if (!$s) return null;
        $candidates=[];
        foreach ($this->upstream(self::input($s,'latent_image')) as $id=>$n) {
            $c=$n['class_type'];
            if ((str_contains(strtolower($c),'latent') || str_contains($c,'Conditioning') || $c==='MiniMaxH3ImageToVideo' || str_ends_with($c,'ImageToVideo')) && isset($n['inputs']['width'],$n['inputs']['height'])) $candidates[]=[(string)$id,$n];
        }
        return self::unique($candidates);
    }
    /** Return a binding only for a single source image reachable through the reference path. */
    public function imageSource($link): ?array {
        $nodes=[];
        foreach ($this->upstream($link) as $id=>$n) if ($n['class_type']==='LoadImage' && is_string($n['inputs']['image']??null)) $nodes[]=[(string)$id,$n];
        return self::unique($nodes);
    }
    public function imageBindings(?array $guider,?array $sampler): array {
        $pos=$this->roleNode($guider,'positive');$ordered=[];$explicit=false;
        if ($pos) {
            foreach ($pos[1]['inputs'] as $k=>$v) if (preg_match('/^images\.image_?(\d+)$/',$k,$m)) {
                $explicit=true;$r=$this->imageSource($v);if (!$r || isset($ordered[(int)$m[1]])) return [];
                $ordered[(int)$m[1]]=$r;
            }
        }
        if (!$explicit) {
            // Single reachable source is safe; multiple unlabelled sources are not ordered by node ID.
            $r=self::unique($this->nodesOf(['LoadImage']));
            if ($r && is_string(self::input($r,'image'))) {
                $reachable=$this->upstream(self::input($sampler??['',[]],'latent_image')) + $this->upstream(self::input($guider??['',[]],'positive')??self::input($guider??['',[]],'conditioning'));
                if (isset($reachable[$r[0]])) $ordered=[1=>$r];
            }
        }
        ksort($ordered);if (!$ordered || count($ordered)>2 || array_keys($ordered)!==range(1,count($ordered)) || count(array_unique(array_column($ordered,0)))!==count($ordered)) return [];
        $out=[];foreach ($ordered as $i=>$r) $out[]=AdapterSupport::nodeBinding($i===1?'input_image':'input_image_2',$r,'image','string',['required'=>true]);
        return $out;
    }
    public static function withoutConflicts(array $bindings): array {
        $byParam=[];$byTarget=[];
        foreach ($bindings as $b) { $p=$b['param'];$k=self::key($b);$byParam[$p][$k]=$b;$byTarget[$k][$p]=true; }
        $out=[];foreach ($byParam as $set) if (count($set)===1) { $b=reset($set);if (count($byTarget[self::key($b)])===1) $out[]=$b; }
        return $out;
    }
}
