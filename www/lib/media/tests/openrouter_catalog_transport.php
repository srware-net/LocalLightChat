<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/../OpenRouterCatalogTransport.php';
require_once __DIR__.'/../OpenRouterVideo.php';
$n=0;
function test(bool $ok,string $label): void { global $n; if (!$ok) throw new RuntimeException($label); $n++; }
function failure(callable $fn,string $expected): string { try {$fn();} catch (RuntimeException $e) {test(str_contains($e->getMessage(),$expected),$e->getMessage()); return $e->getMessage();} throw new RuntimeException('Expected exception'); }
$key='sk-or-test-secret';
$body='{"data":[{"id":"test/model"}]}';
test(llc_or_catalog_decode($body,200,'text/plain','/images/models',$key)['data'][0]['id']==='test/model','JSON with alternate MIME type');
test(llc_or_catalog_decode("\xEF\xBB\xBF".$body,200,'application/json','/images/models',$key)['data'][0]['id']==='test/model','BOM supported');
failure(fn()=>llc_or_catalog_decode('<html>proxy error</html>',200,'text/html','/images/models',$key),'invalid JSON');
failure(fn()=>llc_or_catalog_decode('{"success":true}',200,'application/json','/images/models',$key),'expected a data array');
$msg=failure(fn()=>llc_or_catalog_decode('{"error":{"message":"Bad key '.$key.'"}}',401,'application/json','/videos/models',$key),'HTTP 401');
test(!str_contains($msg,$key),'key redacted');
$calls=[];$request=function($url,$key,$path,$bust)use(&$calls){$calls[]=$bust;return ['data'=>$bust?[['id'=>'test/model']]:[]];};
$r=llc_or_catalog_load('https://openrouter.ai/api/v1/videos/models',$key,'/videos/models',$request);
test($calls===[false,true]&&count($r['data'])===1,'empty edge response retried with cache bust');
$calls=[];$request=function($url,$key,$path,$bust)use(&$calls){$calls[]=$bust;return ['data'=>[]];};
failure(fn()=>llc_or_catalog_load('https://openrouter.ai/api/v1/videos/models',$key,'/videos/models',$request),'zero upstream models twice');
test($calls===[false,true],'retry bounded');
$calls=[];$request=function($url,$key,$path,$bust)use(&$calls){$calls[]=$bust;return ['data'=>[['id'=>'test/model']]];};
llc_or_catalog_load('https://openrouter.ai/api/v1/videos/models',$key,'/videos/models',$request);
test($calls===[false],'no retry for successful catalog');
$m=llc_or_video_catalog_model(['id'=>'test/architecture','architecture'=>['input_modalities'=>['image'],'output_modalities'=>['video']],'supported_frame_images'=>['first_frame']]);
test(!llc_or_video_model_allowed($m,'t2v')&&llc_or_video_model_allowed($m,'i2v'),'legacy architecture capability fallback');
echo "$n catalog transport tests passed.\n";
