<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../OpenRouterVideo.php';
require_once __DIR__.'/../ImageReferences.php';
function check(bool $ok,string $label): void { if(!$ok)throw new RuntimeException('FAIL: '.$label); echo 'PASS: '.$label.PHP_EOL; }
function rejects(callable $fn,string $label): void {try{$fn();}catch(RuntimeException $e){check(true,$label);return;}check(false,$label);}
function llc_upload_hard_limit_bytes(PDO $db): int {return 10*1024*1024;}
function llc_sse_send(array $event): void {$GLOBALS['events'][]=$event;}
class SdTestPDO extends PDO {public function __construct(){}}
$db=new SdTestPDO();
$cfg=llc_sdcpp_video_normalize(['base_url'=>'http://localhost:1234/v1/','width'=>832,'height'=>480,'negative_prompt'=>'blur','steps'=>20,'cfg_scale'=>3.5,'seed'=>-1,'vae_tiling'=>true,'temporal_tiling'=>false,'high_noise_steps'=>-1]);
check($cfg['base_url']==='http://localhost:1234','OpenAI base URL normalized to native server root');
check(llc_sdcpp_video_normalize(['base_url'=>'https://host.example/proxy/sdcpp/v1'])['base_url']==='https://host.example/proxy','native base URL preserves proxy prefix');
check(llc_sdcpp_video_normalize(['base_url'=>'http://v1'])['base_url']==='http://v1','hostname not mistaken for API suffix');
rejects(fn()=>llc_sdcpp_video_normalize(['base_url'=>'file:///tmp/x']),'non-HTTP URL rejected');
rejects(fn()=>llc_sdcpp_video_normalize(['base_url'=>'https://host.example/?secret=1']),'query credentials rejected');
rejects(fn()=>llc_sdcpp_video_normalize(['fps'=>0]),'invalid FPS rejected');
check(llc_or_video_normalize(['provider'=>'openrouter','model'=>'test/model'])['model']==='test/model','legacy OpenRouter configuration retained');
check(llc_or_video_normalize([])['provider']==='comfyui','legacy default remains ComfyUI');
check(llc_or_video_normalize(['provider'=>'sdcpp','sdcpp'=>$cfg])['sdcpp']===$cfg,'SD.cpp settings round-trip');
$caps=['supported_modes'=>['vid_gen'],'output_formats_by_mode'=>['vid_gen'=>['mp4','webm']],'defaults_by_mode'=>['vid_gen'=>['fps'=>16]],'features_by_mode'=>['vid_gen'=>['init_image'=>true,'end_image'=>true]]];
$body=llc_sdcpp_video_payload($cfg,['prompt'=>'walk','duration'=>5,'steps'=>8,'negative_prompt'=>''],$caps,'t2v');
check($body['video_frames']===80&&$body['output_format']==='mp4'&&!isset($body['fps']),'duration uses reported FPS without overriding it');
check($body['sample_params']['sample_steps']===8&&$body['sample_params']['guidance']['txt_cfg']===3.5&&$body['negative_prompt']==='','explicit overrides and nested sampling mapping');
check($body['vae_tiling_params']===['enabled'=>true,'temporal_tiling'=>false]&&$body['high_noise_sample_params']['sample_steps']===-1,'video-specific advanced controls');
check(llc_sdcpp_video_payload(llc_sdcpp_video_normalize([]),['prompt'=>'walk'],['output_formats'=>['webm']],'t2v')===['prompt'=>'walk','output_format'=>'webm','preview'=>'none'],'omitted defaults preserved; WebM fallback');
rejects(fn()=>llc_sdcpp_video_payload($cfg,['prompt'=>'walk','width'=>800],$caps,'t2v'),'incomplete explicit size rejected');
rejects(fn()=>llc_sdcpp_video_payload($cfg,['prompt'=>'walk','images'=>['img_m1_1']],$caps,'t2v'),'T2V cannot silently discard image references');
rejects(fn()=>llc_sdcpp_video_payload($cfg,['prompt'=>'walk','duration'=>2,'video_frames'=>33],$caps,'t2v'),'conflicting timing overrides rejected');
rejects(fn()=>llc_sdcpp_video_result(['output_format'=>'mp4','mime_type'=>'video/mp4','b64_json'=>base64_encode('not video bytes...')]),'invalid video signature rejected');
$binary="\x00\x00\x00\x18ftypisom".str_repeat("\x00",20); // Mock header, not a playable video fixture.
$result=['output_format'=>'mp4','mime_type'=>'video/mp4','b64_json'=>base64_encode($binary),'fps'=>16,'frame_count'=>81];
$posted=[];$paths=[];$statuses=[];
$request=function($cfg,$path,$body=null,$timeout=40,$large=false)use(&$posted,&$paths,$caps,$result){$paths[]=$path;if($path==='/capabilities')return $caps;if($path==='/vid_gen'){$posted[]=$body;return ['id'=>'job_'.count($posted),'status'=>'queued'];}return ['status'=>'completed','result'=>$result];};
$store=function($db,$uid,$bytes,$ext,$mime)use($binary){check($bytes===$binary&&$ext==='mp4'&&$mime==='video/mp4','decoded video handed to attachment storage');return ['file_id'=>'f_mock','mime'=>$mime,'url'=>'/uploads/mock.mp4'];};
$status=function($s)use(&$statuses){$statuses[]=$s;};
$res=llc_sdcpp_video_run($db,'test',$cfg,['prompt'=>'walk'],$status,'t2v',[],$request,$store);
check($res['ok']&&$paths===['/capabilities','/vid_gen','/jobs/job_1']&&$GLOBALS['events'][0]['attachment']['meta']['frames']===81,'mock T2V submit/poll/attachment lifecycle');
$res=llc_sdcpp_video_run($db,'test',$cfg,['prompt'=>'walk'],$status,'t2v',[],$request,$store);
check(!$res['ok']&&count($posted)===1,'duplicate submission prevented');
$png='data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a5e8AAAAASUVORK5CYII=';
$context=[['role'=>'user','attachments'=>[['type'=>'image','data_url'=>$png],['type'=>'image','data_url'=>$png]]]];
$i2v=array_replace($cfg,['frame_mode'=>'both']);
$res=llc_sdcpp_video_run($db,'test',$i2v,['prompt'=>'animate','images'=>['img_m1_1']],$status,'i2v',$context,$request,$store);
check(!$res['ok']&&count($posted)===1,'I2V missing required end frame rejected before submission');
$res=llc_sdcpp_video_run($db,'test',$i2v,['prompt'=>'animate','images'=>['img_m1_1','img_m1_2']],$status,'i2v',$context,$request,$store);
check($res['ok']&&$posted[1]['init_image']===$png&&$posted[1]['end_image']===$png&&!isset($posted[1]['images']),'mock I2V resolves both chat image references');
$cancelled=false;$failRequest=function($cfg,$path,$body=null)use($caps,&$cancelled){if($path==='/capabilities')return $caps;if($path==='/vid_gen')return ['id'=>'job_fail','status'=>'queued'];if($path==='/jobs/job_fail/cancel'){$cancelled=true;return ['status'=>'cancelled'];}throw new RuntimeException('Simulated poll error');};
$res=llc_sdcpp_video_run($db,'test',$cfg,['prompt'=>'failure'],$status,'t2v',[],$failRequest,$store);
check(!$res['ok']&&$cancelled&&$res['job_id']==='job_fail','poll failure requests cancellation');
$res=llc_sdcpp_video_run($db,'test',$cfg,['prompt'=>'failure again'],$status,'t2v',[],$request,$store);
check(!$res['ok']&&count($posted)===2,'uncertain submission prevents automatic retry');
