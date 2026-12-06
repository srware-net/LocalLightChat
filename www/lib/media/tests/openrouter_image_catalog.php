<?php
declare(strict_types=1);
require_once __DIR__ . '/../OpenRouterImageCatalog.php';
error_reporting(E_ALL);
set_error_handler(static function($level,$message,$file,$line){throw new ErrorException($message,0,$level,$file,$line);});
$count=0;
function check_image($condition,string $message): void {
  global $count;
  if (!$condition) throw new RuntimeException($message);
  $count++;
}
// Fixtures based on the documented and currently served Images API schema.
$modern = [
  'id'=>'black-forest-labs/flux-3-1-image','name'=>'FLUX 3.1 Image',
  'architecture'=>['input_modalities'=>['text','image'],'output_modalities'=>['image']],
  'input_modalities'=>[['type'=>'text'],['type'=>'image','supported_inputs'=>['references'=>['type'=>'integer','min'=>0,'max'=>10]]]],
  'output_modalities'=>[['type'=>'image','supported_parameters'=>['resolution'=>['type'=>'enum','values'=>['1K','2K','4K']], 'output_format'=>['type'=>'enum','values'=>['jpeg','png']]]]],
  'supported_parameters'=>['input_references'=>['type'=>'range','min'=>0,'max'=>10,'min_edge'=>256]],
];
$m=llc_or_image_catalog_model($modern);
check_image($m!==null && $m['supports_generation'] && $m['supports_editing'],'current catalog model supports both modes');
check_image($m['input_modalities']===['text','image'] && $m['output_modalities']===['image'],'typed modalities normalized');
check_image($m['max_input_references']===10 && $m['supported_parameters']['input_references']['min_edge']===256,'legacy range metadata preserved');
check_image($m['supported_parameters']['resolution']['values']===['1K','2K','4K'],'nested output params read');
$nested=$modern; unset($nested['supported_parameters']);
$m=llc_or_image_catalog_model($nested);
check_image($m['supports_editing'] && $m['max_input_references']===10,'nested-only reference limits');
$legacy=['id'=>'old/model','input_modalities'=>['text','image'],'output_modalities'=>['image'],'supported_parameters'=>['input_references'=>['min'=>0,'max'=>2]]];
$m=llc_or_image_catalog_model($legacy);
check_image($m['supports_editing'] && $m['supports_generation'],'legacy string schema');
$arch=['id'=>'old/architecture','architecture'=>['input_modalities'=>['text'],'output_modalities'=>['image']]];
$m=llc_or_image_catalog_model($arch);
check_image($m['supports_generation'] && !$m['supports_editing'],'legacy architecture fallback');
$arch['output_modalities']=[['unexpected'=>true]];
check_image(llc_or_image_catalog_model($arch)['output_modalities']===['image'],'fallback for invalid descriptors');
$editOnly=$nested; $editOnly['input_modalities'][1]['supported_inputs']['references']['min']=1;
$m=llc_or_image_catalog_model($editOnly);
check_image(!$m['supports_generation'] && $m['supports_editing'],'required references exclude generation');
$editOnly['input_modalities'][1]['supported_inputs']['references']['min']=5;
check_image(llc_or_image_catalog_model($editOnly)===null,'minimum exceeds application limit');
$zero=$nested; $zero['input_modalities'][1]['supported_inputs']['references']['max']=0;
$m=llc_or_image_catalog_model($zero);
check_image($m['supports_generation'] && !$m['supports_editing'],'zero max excludes edit');
$text=['id'=>'recraft/recraft-v2','input_modalities'=>[['type'=>'text']],'output_modalities'=>[['type'=>'image']]];
$m=llc_or_image_catalog_model($text);
check_image($m['supports_generation'] && !$m['supports_editing'],'typed text-only');
$unknown=$legacy; unset($unknown['supported_parameters']);
$m=llc_or_image_catalog_model($unknown);
check_image($m['supports_editing'] && $m['max_input_references']===null,'explicit image input with unknown max');
$svg=$nested; $svg['output_modalities'][0]['supported_parameters']['output_format']['values']=['svg'];
check_image(llc_or_image_catalog_model($svg)===null,'nested SVG-only excluded');
$nonImage=$text; $nonImage['output_modalities']=[['type'=>'video']];
check_image(llc_or_image_catalog_model($nonImage)===null,'non-image output excluded');
$imageOnly=$nested; array_shift($imageOnly['input_modalities']);
$m=llc_or_image_catalog_model($imageOnly);
check_image(!$m['supports_generation'] && $m['supports_editing'],'image-only input not generation');
check_image(llc_or_image_catalog_model(['name'=>'invalid'])===null,'invalid id skipped');
check_image(count(llc_or_image_parse_catalog(['data'=>[$modern,$text,$svg,null]]))===2,'catalog filters');
check_image(llc_or_image_parse_catalog(['data'=>[]])===[],'empty catalog valid');
try { llc_or_image_parse_catalog(['unexpected'=>[]]); check_image(false,'missing data must throw'); } catch (RuntimeException $e) {check_image(str_contains($e->getMessage(),'missing data list'),'bad catalog diagnostic');}
echo "$count OpenRouter image catalog tests passed.\n";
