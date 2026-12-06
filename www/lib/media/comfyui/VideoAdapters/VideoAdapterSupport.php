<?php
declare(strict_types=1);
namespace LLC\Media\ComfyUI\VideoAdapters;

use LLC\Media\ComfyUI\WorkflowGraph;
use LLC\Media\ComfyUI\Adapters\AdapterSupport;

/** Shared graph queries for video family adapters. Never evaluate workflow expressions. */
final class VideoAdapterSupport {
    public static function unique(WorkflowGraph $g, callable $predicate): ?array {
        $nodes=$g->all($predicate); return count($nodes)===1?$nodes[0]:null;
    }
    public static function node(WorkflowGraph $g,string $class): ?array {
        return self::unique($g,fn($id,$n)=>$n['class_type']===$class);
    }
    public static function input(array $ref,string $key) { return $ref[1]['inputs'][$key]??null; }
    public static function literal(array $ref,string $key): bool { return is_scalar(self::input($ref,$key)); }
    public static function binding(string $param,array $ref,string $key,string $cast): array {
        return AdapterSupport::nodeBinding($param,$ref,$key,$cast);
    }
    /** Resolve a numeric input or its directly linked primitive, not an arbitrary computed value. */
    public static function numericBinding(WorkflowGraph $g,string $param,array $ref,string $key,string $cast='int'): ?array {
        $v=self::input($ref,$key);
        if (is_int($v)||is_float($v)) return self::binding($param,$ref,$key,$cast);
        if (!$g->isLink($v) || $v[1]!==0) return null;
        $src=$g->linkedNode($v);
        if (!$src || !in_array($src[1]['class_type'],['PrimitiveInt','PrimitiveFloat'],true)) return null;
        $value=self::input($src,'value');
        return is_int($value)||is_float($value)?self::binding($param,$src,'value',$cast):null;
    }
    /** Follow the actual positive/negative edge; never infer from node ordering. */
    public static function promptBinding(WorkflowGraph $g,array $condition,string $key,string $param): ?array {
        $link=self::input($condition,$key);
        if (!$g->isLink($link)) return null;
        $enc=$g->linkedNode($link);
        if (!$enc || $enc[1]['class_type']!=='CLIPTextEncode') return null;
        $v=self::input($enc,'text');
        if (is_string($v)) return self::binding($param,$enc,'text','string');
        if (!$g->isLink($v)) return null;
        $src=$g->linkedNode($v);
        if (!$src || !in_array($src[1]['class_type'],['PrimitiveString','PrimitiveStringMultiline'],true)||!is_string(self::input($src,'value'))) return null;
        return self::binding($param,$src,'value','string');
    }
    public static function output(WorkflowGraph $g): ?array {
        $save=self::node($g,'SaveVideo');
        if (!$save) return null;
        $create=$g->linkedNode(self::input($save,'video'));
        return $create && $create[1]['class_type']==='CreateVideo'?$create:null;
    }
    /** Follow explicit frame roles, not node ordering. A single unambiguous source is a safe generic fallback. */
    public static function imageBindings(WorkflowGraph $g): array {
        $a=new \LLC\Media\ComfyUI\GenericGraphAnalysis($g);
        $s=$a->primarySampler(); $latent=$a->latent($s);
        $loaders=$a->nodesOf(['LoadImage']);
        $refs=[]; $explicit=false;
        if ($latent) {
            foreach (['first_frame'=>'input_image','start_image'=>'input_image','last_frame'=>'input_image_2','end_image'=>'input_image_2'] as $key=>$param) {
                $v=self::input($latent,$key); if (!$g->isLink($v)) continue;
                $explicit=true;$ref=$a->imageSource($v);
                if (!$ref || (isset($refs[$param]) && $refs[$param][0]!==$ref[0])) return [];
                $refs[$param]=$ref;
            }
        }
        if (!$explicit && count($loaders)===1 && $s) {
            $guider=$a->guider($s);
            $reachable=$a->upstream(self::input($s,'latent_image')) + $a->upstream(self::input($guider,'positive')) + $a->upstream(self::input($guider,'conditioning'));
            // Look for a real conditioning image edge, not a LoadImage used only to calculate dimensions.
            foreach ($reachable as $id=>$n) {
                $class=strtolower($n['class_type']);
                if (!preg_match('/(?:imgtovideo|imagetovideo|imageconditioning|referenceimage)/',$class)) continue;
                foreach (['image','start_image','first_frame','reference_image'] as $key) {
                    $r=$a->imageSource($n['inputs'][$key]??null);
                    if ($r && $r[0]===$loaders[0][0]) $refs['input_image']=$r;
                }
            }
        }
        if (!isset($refs['input_image']) || count($refs)!==count($loaders) || count(array_unique(array_column($refs,0)))!==count($refs)) return [];
        $out=[]; foreach (['input_image','input_image_2'] as $param) if (isset($refs[$param]) && is_string(self::input($refs[$param],'image'))) $out[]=self::binding($param,$refs[$param],'image','string');
        return count($out)===count($loaders)?$out:[];
    }
    public static function directLatentBindings(WorkflowGraph $g,array $latent,array $create): ?array {
        $b=[];
        foreach (['width','height'] as $k) {
            $x=self::numericBinding($g,$k,$latent,$k); if (!$x) return null; $b[]=$x;
        }
        // Duration is in seconds at the tool boundary; VideoWorkflow translates
        // to the latent's frame count and back using the plan's timing metadata.
        if (!is_int(self::input($latent,'length'))) return null;
        $b[]=self::binding('duration',$latent,'length','int');
        $fps=self::numericBinding($g,'fps',$create,'fps'); if (!$fps) return null; $b[]=$fps;
        return $b;
    }
}
