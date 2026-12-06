<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../OpenRouterVideo.php';
function check(bool $ok,string $label): void {if(!$ok)throw new RuntimeException('FAIL: '.$label);echo 'PASS: '.$label.PHP_EOL;}
// Documented Models V2 shape, with legacy fields present or absent.
$typed=['id'=>'google/veo-3.1','name'=>'Veo','input_modalities'=>[
  ['type'=>'text'],['type'=>'image','supported_inputs'=>['role'=>['type'=>'enum','values'=>['first_frame','last_frame','reference']]]]
],'output_modalities'=>[['type'=>'video','supported_parameters'=>[
  'duration'=>['type'=>'enum','values'=>[4,6,8]],'resolution'=>['type'=>'enum','values'=>['720p','1080p']],
  'aspect_ratio'=>['type'=>'enum','values'=>['16:9','9:16']],'size'=>['type'=>'enum','values'=>['1280x720']],
  'seed'=>['type'=>'integer'],'generate_audio'=>['type'=>'boolean']
]]],'upscale_factor'=>null,'creativity'=>null,'generate_audio'=>false,'pricing_skus'=>['duration_seconds'=>'0.40']];
$legacy=['id'=>'old/model','input_modalities'=>['text','image'],'supported_frame_images'=>['first_frame'],'supported_durations'=>[5]];
$refOnly=['id'=>'test/reference','input_modalities'=>[['type'=>'image','supported_inputs'=>['role'=>['values'=>['reference']]]]]];
$imageOnly=['id'=>'test/i2v','input_modalities'=>[['type'=>'image','supported_inputs'=>['role'=>['values'=>['first_frame']]]]]];
$textOnly=['id'=>'test/t2v','input_modalities'=>[['type'=>'text']]];
$unknown=['id'=>'old/no-modalities','supported_frame_images'=>['first_frame']];
$upscale=['id'=>'test/enhance','input_modalities'=>[['type'=>'video']],'output_modalities'=>[['type'=>'video','supported_parameters'=>['upscale_factor'=>['type'=>'number']]]]];
$catalog=llc_or_video_parse_catalog(['data'=>[$typed,$legacy,$refOnly,$imageOnly,$textOnly,$unknown,$upscale,['id'=>'test/upscaler'],['id'=>'test/creativity','creativity'=>['low']],['id'=>'test/notvideo','output_modalities'=>[['type'=>'image']]],['name'=>'invalid']]]);
$ids=fn(string $mode)=>array_column(array_values(array_filter($catalog,fn($m)=>llc_or_video_model_allowed($m,$mode))),'id');
check($ids('t2v')===['google/veo-3.1','old/model','test/t2v','old/no-modalities'],'T2V supports typed and legacy modalities, excluding image-only and upscalers');
check($ids('i2v')===['google/veo-3.1','old/model','test/i2v','old/no-modalities'],'I2V requires first-frame capability; reference-only excluded');
$m=$catalog[0];
check($m['input_modalities']===['text','image'],'typed descriptors normalized');
check($m['supported_frame_images']===['first_frame','last_frame'],'nested frame roles recognized');
check($m['supported_durations']===[4,6,8]&&$m['supported_resolutions']===['720p','1080p']&&$m['supported_aspect_ratios']===['16:9','9:16']&&$m['supported_sizes']===['1280x720'],'nested output enums normalized');
check($m['seed']===true&&$m['generate_audio']===false&&$m['pricing_skus']===$typed['pricing_skus'],'seed capability, audio default and prices preserved');
$flat=llc_or_video_catalog_model(array_replace($typed,['supported_durations'=>[5],'supported_frame_images'=>['first_frame'],'seed'=>false]));
check($flat['supported_durations']===[5]&&$flat['supported_frame_images']===['first_frame']&&$flat['seed']===false,'explicit flat capabilities take precedence');
$nulls=llc_or_video_catalog_model(array_replace($typed,['supported_durations'=>null,'supported_frame_images'=>null,'seed'=>null]));
check($nulls['supported_durations']===[4,6,8]&&$nulls['supported_frame_images']===['first_frame','last_frame']&&$nulls['seed']===true,'null legacy fields fall back to V2 descriptors');
check(llc_or_video_model_allowed($typed,'t2v'),'mode check handles raw typed input');
check(llc_or_video_parse_catalog(['data'=>[]])===[],'genuinely empty upstream catalog accepted');
try{llc_or_video_parse_catalog(['unexpected'=>[]]);$invalid=false;}catch(RuntimeException $e){$invalid=true;}
check($invalid,'malformed upstream catalog raises explicit error');
$cfg=llc_or_video_normalize(['provider'=>'openrouter','model'=>$m['id'],'frame_mode'=>'both']);
$body=llc_or_video_payload($cfg,$m,['prompt'=>'animate','duration'=>6,'resolution'=>'720p','aspect_ratio'=>'16:9','seed'=>42],'i2v');
check($body===['model'=>$m['id'],'prompt'=>'animate','duration'=>6,'resolution'=>'720p','aspect_ratio'=>'16:9','seed'=>42],'I2V payload validation accepts normalized capabilities');
$body=llc_or_video_payload($cfg,$m,['prompt'=>'generate','size'=>'1280x720'],'t2v');
check($body['size']==='1280x720','T2V payload validation accepts normalized capabilities');
