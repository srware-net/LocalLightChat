<?php
declare(strict_types=1);

namespace LLC\Media\ComfyUI;

use LLC\Media\ComfyUI\Adapters\AdapterInterface;
use LLC\Media\ComfyUI\Adapters\AdapterRegistry;

final class WorkflowAnalyzer
{
    /** @var AdapterInterface[] */
    private array $adapters;

    public function __construct(?array $adapters = null)
    {
        $this->adapters = $adapters ?? AdapterRegistry::defaults();
    }

    public function analyze(array $workflow, string $action): array
    {
        $action = $action === 'edit' ? 'edit' : 'generate';
        $graph = new WorkflowGraph($workflow);
        $capabilities = $this->inferCapabilities($graph, $action);
        $actions = [$action => $this->analyzeAction($graph, $action)];

        // Explicit dual-mode workflows (for example a real Generate/Edit switch)
        // are analyzed for both actions immediately. This lets one stored profile
        // carry both plans later without changing the plan format again.
        foreach ($capabilities as $capability) {
            if ($capability === $action || !in_array($capability, ['generate','edit'], true)) continue;
            $actions[$capability] = $this->analyzeAction($graph, $capability);
        }

        return BindingPlan::makeBundle($workflow, $capabilities, $actions);
    }

    private function analyzeAction(WorkflowGraph $graph, string $action): array
    {
        $bindings = [];
        $flags = [];
        $detectors = [];
        $warnings = [];

        foreach ($this->adapters as $adapter) {
            try { $result = $adapter->inspect($graph, $action); }
            catch (\Throwable $e) {
                $warnings[] = 'Adapter ' . $adapter->id() . ' could not analyze this workflow. Using generic detection.';
                continue;
            }
            if (!is_array($result)) continue;
            $detectors[] = (string)($result['id'] ?? $adapter->id());
            foreach (($result['bindings'] ?? []) as $binding) if (is_array($binding)) $bindings[] = $binding;
            foreach (($result['flags'] ?? []) as $key => $value) $flags[(string)$key] = $value;
            foreach (($result['warnings'] ?? []) as $warning) if ((string)$warning !== '') $warnings[] = (string)$warning;
            break;
        }

        // A specific adapter owns any parameter it claims. Generic bindings only fill gaps.
        // Prefer real save outputs; a preview-only side branch is not an output target.
        $saveClasses=['SaveImage','SaveAnimatedWEBP','SaveAnimatedPNG'];
        if (!$graph->first(fn($id,$n)=>in_array($n['class_type']??'', $saveClasses,true))) $saveClasses=['PreviewImage'];
        $genericGraph = GenericGraphAnalysis::outputGraph($graph, $saveClasses);
        $generic = $this->analyzeGeneric($genericGraph, $action, $flags);
        $claimed = array_column($bindings, 'param');
        $targets = [];
        foreach ($bindings as $b) {
            $selector = $b['selector'] ?? [];
            $id = is_array($selector) ? $graph->findNodeId($selector) : null;
            $path = $b['path'] ?? null;
            if (is_string($path)) $path = explode('.', $path);
            if ($id !== null) $targets[json_encode([$id,$path])] = true;
        }
        foreach ($generic as $b) {
            if (in_array($b['param'], $claimed, true) || isset($targets[GenericGraphAnalysis::key($b)])) continue;
            $bindings[] = $b;
        }
        $params = array_column($bindings, 'param');
        if (!array_intersect(['prompt','prompt_clip_l','prompt_t5xxl'], $params)) $warnings[] = 'No unambiguous prompt binding found. Check the workflow and add a manual binding.';
        if ($action === 'edit' && !in_array('input_image',$params,true)) $warnings[] = 'No unambiguous source image binding found. Check the source image order and add manual bindings.';
        if (!$detectors) $warnings[] = 'Generic detection: unrecognized or ambiguous inputs remain unchanged. Review the bindings before running.';
        return [
            'detector' => $detectors ? implode('+', $detectors) . '+generic' : 'generic',
            'bindings' => $this->dedupeBindings($bindings),
            'warnings' => $warnings,
        ];
    }

    private function analyzeGeneric(WorkflowGraph $graph, string $action, array $flags): array
    {
        $a = new GenericGraphAnalysis($graph);
        $s = $a->primarySampler(); $guider = $a->guider($s);
        $out = $a->prompts($guider, true);
        // Preserve the generation guidance policy: classic CFG is not silently overridden.
        $out = array_merge($out,$a->sampling($s,$guider,$action==='edit'||!empty($flags['allow_cfg_guidance'])));
        $latent = $a->latent($s);
        if ($latent) {
            foreach (['width','height','batch_size'] as $param) if ($b=$a->scalar($param,$latent,$param,'int')) $out[]=$b;
        }
        if ($action==='edit') {
            $images=$a->imageBindings($guider,$s);
            $out=array_merge($out,$images);
            if (count($images)===1) {
                // Only expose a unique resize stage connected to the reference image.
                $sourceId=$images[0]['selector']['id'];
                $scales=$graph->all(function($id,$n) use ($a,$sourceId) {
                    $c=$n['class_type'];
                    if ($c==='ImageScaleToTotalPixels') $input='image';
                    elseif ($c==='ResizeImageMaskNode' && ($n['inputs']['resize_type']??null)==='scale total pixels') $input='input';
                    else return false;
                    $r=$a->imageSource($n['inputs'][$input]??null);
                    return $r && $r[0]===$sourceId;
                });
                if ($r=GenericGraphAnalysis::unique($scales)) {
                    $key=$r[1]['class_type']==='ResizeImageMaskNode'?'resize_type.megapixels':'megapixels';
                    if ($b=$a->scalar('megapixels',$r,$key,'float')) $out[]=$b;
                }
            }
        }
        $groups=['prompt'=>'prompt','prompt_clip_l'=>'prompt','prompt_t5xxl'=>'prompt','negative_prompt'=>'prompt','input_image'=>'images','input_image_2'=>'images','seed'=>'seed_steps','steps'=>'seed_steps','guidance'=>'guidance','width'=>'size','height'=>'size','batch_size'=>'batch','megapixels'=>'megapixels'];
        return GenericGraphAnalysis::withoutConflicts(array_values(array_filter($out,fn($b)=>empty($flags['skip_generic_'.($groups[$b['param']]??'')]))));
    }

    private function inferCapabilities(WorkflowGraph $graph, string $action): array
    {
        // Keep capability inference conservative. The action the user is
        // configuring is always supported. A workflow is marked dual-mode only
        // when it exposes an explicit switch whose title says Image Edit.
        $caps = [$action];
        $switch = $graph->first(function($id,$n) use ($graph) {
            $title = $graph->lower($graph->title($n));
            return str_contains($title, 'switch to image edit') || str_contains($title, 'image edit switch');
        });
        if ($switch) $caps = ['generate','edit'];
        return $caps;
    }

    private function dedupeBindings(array $bindings): array
    {
        $out = [];
        $seen = [];
        foreach ($bindings as $binding) {
            if (!is_array($binding)) continue;
            $key = json_encode([
                $binding['param'] ?? null,
                $binding['selector'] ?? null,
                $binding['path'] ?? null,
                array_key_exists('value', $binding) ? $binding['value'] : null,
                $binding['when_any_params'] ?? null,
                $binding['when_all_params'] ?? null,
            ], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $out[] = $binding;
        }
        return $out;
    }
}
