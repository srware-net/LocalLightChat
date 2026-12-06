<?php
declare(strict_types=1);

// Native sd-server video API (not the OpenAI-compatible image endpoints).
function llc_sdcpp_video_fields(): array {
  return ['width'=>[64,4096], 'height'=>[64,4096], 'video_frames'=>[1,4096], 'fps'=>[1,240], 'seed'=>[-1,PHP_INT_MAX], 'steps'=>[1,1000], 'high_noise_steps'=>[-1,1000], 'cfg_scale'=>[0,1000], 'guidance'=>[0,1000], 'flow_shift'=>[0,1000], 'moe_boundary'=>[0,1]];
}
function llc_sdcpp_video_normalize(array $raw): array {
  if(!is_string($raw['base_url']??'')||!is_string($raw['api_key']??''))throw new RuntimeException('Invalid SD.cpp URL or API key.');
  $url=trim($raw['base_url']??'');
  if ($url!=='') {
    $p=parse_url($url);
    if (!filter_var($url,FILTER_VALIDATE_URL)||!is_array($p)||!in_array(strtolower($p['scheme']??''),['http','https'],true)||isset($p['user'])||isset($p['pass'])||isset($p['query'])||isset($p['fragment'])) throw new RuntimeException('Invalid SD.cpp video server URL.');
    $url=rtrim($url,'/');
    $path=rtrim($p['path']??'','/');
    if(preg_match('~/(?:sdcpp/v1|v1)$~',$path,$m))$url=substr($url,0,-strlen($m[0]));
  }
  $key=trim($raw['api_key']??'');
  if(strlen($key)>512||preg_match('/[\r\n]/',$key)||$key==='********')throw new RuntimeException('Invalid SD.cpp API key.');
  $timeout=$raw['timeout']??1800;$frame=$raw['frame_mode']??'first';$format=$raw['output_format']??'auto';
  if(!is_int($timeout)||$timeout<30||$timeout>14400||!in_array($frame,['first','both'],true)||!in_array($format,['auto','mp4','webm'],true))throw new RuntimeException('Invalid SD.cpp video timeout, frame mode or output format.');
  $c=['base_url'=>$url,'api_key'=>$key,'timeout'=>$timeout,'frame_mode'=>$frame,'output_format'=>$format];
  foreach(['vae_tiling','temporal_tiling'] as $k){if(!isset($raw[$k]))continue;if(!is_bool($raw[$k]))throw new RuntimeException('Invalid SD.cpp video '.$k.'.');$c[$k]=$raw[$k];}
  foreach(llc_sdcpp_video_fields() as $k=>[$min,$max]){
    $v=$raw[$k]??null;if($v===null||$v==='')continue;
    $float=in_array($k,['cfg_scale','guidance','flow_shift','moe_boundary'],true);
    if(($float?(!is_int($v)&&!is_float($v)):!is_int($v))||!is_finite((float)$v)||$v<$min||$v>$max||($k==='high_noise_steps'&&$v===0))throw new RuntimeException('Invalid SD.cpp video '.$k.'.');
    $c[$k]=$v;
  }
  foreach(['negative_prompt','sampling_method','scheduler'] as $k){
    $v=$raw[$k]??null;if($v===null||$v==='')continue;
    if(!is_string($v)||strlen($v)>($k==='negative_prompt'?16000:100))throw new RuntimeException('Invalid SD.cpp video '.$k.'.');$c[$k]=$v;
  }
  return $c;
}
function llc_sdcpp_video_payload(array $cfg,array $args,array $caps,string $mode): array {
  $prompt=$args['prompt']??null;if(!is_string($prompt)||trim($prompt)==='')throw new RuntimeException('Missing video prompt.');
  $allowed=['prompt','negative_prompt','width','height','duration','video_frames','fps','seed','steps','cfg_scale'];
  if($mode==='i2v')$allowed[]='images';
  foreach($args as $k=>$v)if(!in_array($k,$allowed,true))throw new RuntimeException('Unsupported SD.cpp video parameter: '.$k);
  if(isset($args['width'])!==isset($args['height']))throw new RuntimeException('Specify both width and height for an exact size.');
  $v=llc_sdcpp_video_normalize(array_replace($cfg,array_intersect_key($args,array_flip($allowed))));
  $defaults=$caps['defaults_by_mode']['vid_gen']??$caps['defaults']??[];
  if(isset($args['duration'])){
    if(isset($args['video_frames']))throw new RuntimeException('Specify duration or frame count, not both.');
    $d=$args['duration'];$fps=$v['fps']??$defaults['fps']??null;
    if(!is_numeric($d)||!is_finite((float)$d)||$d<=0||$d>60||!is_int($fps)||$fps<1||$fps>240||$d*$fps>4096)throw new RuntimeException('Invalid duration or unavailable FPS; configure FPS or specify frame count.');
    $v['video_frames']=max(1,(int)round($d*$fps));
  }
  $formats=$caps['output_formats_by_mode']['vid_gen']??$caps['output_formats']??[];
  $format=$v['output_format'];if($format==='auto')$format=in_array('mp4',$formats,true)?'mp4':'webm';
  if($formats&&!in_array($format,$formats,true))throw new RuntimeException('SD.cpp server does not support '.$format.' output. Select a supported browser video format or enable FFmpeg.');
  $body=['prompt'=>$prompt,'output_format'=>$format,'preview'=>'none'];
  foreach(['negative_prompt','width','height','video_frames','fps','seed','moe_boundary'] as $k)if(array_key_exists($k,$v))$body[$k]=$v[$k];
  // An explicit empty negative prompt clears a saved value.
  if(array_key_exists('negative_prompt',$args)&&$args['negative_prompt']==='')$body['negative_prompt']='';
  foreach(['steps'=>'sample_steps','sampling_method'=>'sample_method','scheduler'=>'scheduler','flow_shift'=>'flow_shift'] as $k=>$native)if(isset($v[$k]))$body['sample_params'][$native]=$v[$k];
  foreach(['cfg_scale'=>'txt_cfg','guidance'=>'distilled_guidance'] as $k=>$native)if(isset($v[$k]))$body['sample_params']['guidance'][$native]=$v[$k];
  if(isset($v['high_noise_steps']))$body['high_noise_sample_params']['sample_steps']=$v['high_noise_steps'];
  if(isset($v['vae_tiling']))$body['vae_tiling_params']['enabled']=$v['vae_tiling'];
  if(isset($v['temporal_tiling']))$body['vae_tiling_params']['temporal_tiling']=$v['temporal_tiling'];
  return $body;
}
function llc_sdcpp_video_json(array $cfg,string $path,?array $body=null,int $timeout=40,bool $large=false): array {
  $headers=['Accept: application/json'];if($cfg['api_key']!=='')$headers[]='Authorization: Bearer '.$cfg['api_key'];
  $ch=curl_init($cfg['base_url'].'/sdcpp/v1'.$path);$raw='';$overflow=false;
  // The documented job result embeds base64. Cap the response and account for
  // the JSON string, decoded result and binary video in PHP memory.
  $limit=$large?90*1024*1024:2*1024*1024;
  $mem=trim((string)ini_get('memory_limit'));
  if($mem!==''&&$mem!=='-1'){$n=(int)$mem;$unit=strtolower(substr($mem,-1));$n*=match($unit){'g'=>1073741824,'m'=>1048576,'k'=>1024,default=>1};$limit=min($limit,max(0,(int)(($n-memory_get_usage(true)-16*1024*1024)/4)));}
  $opts=[CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>max(1,$timeout),CURLOPT_WRITEFUNCTION=>static function($ch,string $chunk)use(&$raw,&$overflow,$limit):int{if(strlen($raw)+strlen($chunk)>$limit){$overflow=true;return 0;}$raw.=$chunk;return strlen($chunk);}];
  if($body!==null){$headers[]='Content-Type: application/json';$opts[CURLOPT_POST]=true;$opts[CURLOPT_POSTFIELDS]=json_encode($body,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);}
  $opts[CURLOPT_HTTPHEADER]=$headers;curl_setopt_array($ch,$opts);
  try{$ok=curl_exec($ch);$code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);$err=curl_error($ch);}finally{curl_close($ch);}
  if($overflow)throw new RuntimeException('SD.cpp response exceeds the safe PHP memory/video size limit. Use a smaller video or increase PHP memory_limit.');
  $j=json_decode($raw,true);unset($raw);
  if($ok===false||$code<200||$code>=300||!is_array($j)){
    $msg=$j['error']??$err?:'Invalid response';if(is_array($msg))$msg=$msg['message']??'API error';
    throw new RuntimeException('SD.cpp video HTTP '.$code.': '.(is_string($msg)?substr($msg,0,1000):'API error'),$code);
  }
  return $j;
}
function llc_sdcpp_video_result(array $result): array {
  $ext=$result['output_format']??'';$mime=match($ext){'mp4'=>'video/mp4','webm'=>'video/webm',default=>throw new RuntimeException('SD.cpp did not return MP4 or WebM.')};
  $encoded=$result['b64_json']??null;
  if(($result['mime_type']??null)!==$mime||!is_string($encoded)||strlen($encoded)>88*1024*1024)throw new RuntimeException('Invalid or oversized SD.cpp video result.');
  $bytes=base64_decode($encoded,true);
  if(!is_string($bytes)||strlen($bytes)<16||($ext==='mp4'&&substr($bytes,4,4)!=='ftyp')||($ext==='webm'&&substr($bytes,0,4)!=="\x1a\x45\xdf\xa3"))throw new RuntimeException('SD.cpp returned invalid video bytes.');
  return [$bytes,$ext,$mime];
}
function llc_sdcpp_video_store(PDO $db,string $uid,string $bytes,string $ext,string $mime): array {
  $dir=llc_uploads_dir();if(!is_dir($dir)&&!@mkdir($dir,0755,true)&&!is_dir($dir))throw new RuntimeException('Cannot create uploads directory.');
  $id='f_'.bin2hex(random_bytes(8));$stored=$id.'.'.$ext;$path=$dir.'/'.$stored;$tmp=$path.'.part';$size=strlen($bytes);
  try {
    if(file_put_contents($tmp,$bytes,LOCK_EX)!==$size||!rename($tmp,$path))throw new RuntimeException('Cannot save SD.cpp video.');
    $name='sdcpp-video-'.gmdate('Ymd-His').'-'.substr($id,-6).'.'.$ext;
    $db->prepare('INSERT INTO files (id,user_id,original_name,stored_name,mime,size,created_at) VALUES (?,?,?,?,?,?,?)')->execute([$id,$uid,$name,$stored,$mime,$size,gmdate('c')]);
    return ['file_id'=>$id,'name'=>$name,'mime'=>$mime,'size'=>$size,'url'=>llc_base_url().'/uploads/'.rawurlencode($stored)];
  }catch(Throwable $e){@unlink($path);throw $e;}finally{@unlink($tmp);}
}
function llc_sdcpp_video_run(PDO $db,string $uid,array $cfg,array $args,callable $status,string $mode,array $context,?callable $request=null,?callable $store=null): array {
  // Injectable transports keep the provider testable without GPU hardware.
  $request??='llc_sdcpp_video_json';$store??='llc_sdcpp_video_store';
  static $submissionUncertain=false,$submitted=[];
  $id='';$active=false;$previousAbort=ignore_user_abort(true);
  try {
    @set_time_limit(0);
    if($submissionUncertain)throw new RuntimeException('An SD.cpp submission in this turn failed or is unresolved. Do not retry automatically.');
    if($cfg['base_url']==='')throw new RuntimeException('Configure SD.cpp in Settings → Video.');
    $status('SD.cpp · Checking server capabilities…');$caps=$request($cfg,'/capabilities');
    if(isset($caps['supported_modes'])&&!in_array('vid_gen',(array)$caps['supported_modes'],true))throw new RuntimeException('The currently configured SD.cpp model does not support video generation.');
    $body=llc_sdcpp_video_payload($cfg,$args,$caps,$mode);
    if($mode==='i2v'){
      $count=$cfg['frame_mode']==='both'?2:1;$refs=$args['images']??null;
      if(!is_array($refs)||!array_is_list($refs)||count($refs)!==$count)throw new RuntimeException('Provide exactly '.$count.' chat image reference(s), first then last.');
      foreach($refs as $ref)if(!is_string($ref)||!preg_match('/^img_m[1-9][0-9]*_[1-9][0-9]*$/D',$ref))throw new RuntimeException('Invalid chat image reference.');
      $features=$caps['features_by_mode']['vid_gen']??$caps['features']??[];
      if(($features['init_image']??null)===false||($count===2&&($features['end_image']??null)===false))throw new RuntimeException('The SD.cpp model does not support the selected frame mode.');
      $images=\LLC\Media\ImageReferences::resolve($context,$refs);
      foreach($images as $i=>$a)$body[$i===0?'init_image':'end_image']=llc_or_video_frame($db,$uid,$a);
    }
    if(connection_aborted())throw new RuntimeException('Chat disconnected before submission.');
    $fingerprint=hash('sha256',$uid.'|'.$cfg['base_url'].'|'.json_encode($body,JSON_THROW_ON_ERROR));
    if(isset($submitted[$fingerprint]))throw new RuntimeException('Identical SD.cpp video already submitted in this turn. Do not automatically resubmit.');
    $status('SD.cpp · Submitting video job…');$submitted[$fingerprint]=true;$submissionUncertain=true;
    $job=$request($cfg,'/vid_gen',$body,60);unset($body);
    $id=(string)($job['id']??'');if(!preg_match('/^[a-zA-Z0-9_-]{1,200}$/D',$id)){$id='';throw new RuntimeException('SD.cpp returned no valid job ID; submission was not retried.');}
    $active=true;$path='/jobs/'.rawurlencode($id);$deadline=microtime(true)+$cfg['timeout'];
    while(true){
      $state=$job['status']??'';
      if(in_array($state,['completed','failed','cancelled'],true)){$active=false;break;}
      if(!in_array($state,['queued','loading','generating','running','pending'],true))throw new RuntimeException('Unknown SD.cpp job status.');
      $progress=is_array($job['progress']??null)?$job['progress']:[];
      $stage=is_string($progress['stage']??null)?preg_replace('/[^a-zA-Z0-9_ -]/','',substr($progress['stage'],0,60)):'';
      $detail=is_string($progress['detail']??null)?preg_replace('/[^a-zA-Z0-9_ -]/','',substr($progress['detail'],0,60)):'';
      $counts=is_int($progress['completed']??null)&&is_int($progress['total']??null)&&$progress['total']>0?' · '.$progress['completed'].'/'.$progress['total']:'';
      $status('SD.cpp · '.($stage?:$state).($detail!==''?' · '.$detail:'').$counts.' · '.$id);
      if(connection_aborted())throw new RuntimeException('Chat disconnected; requesting cancellation.');
      if(microtime(true)>=$deadline)throw new RuntimeException('SD.cpp video wait timed out; requesting cancellation.');
      sleep(2);$job=$request($cfg,$path,null,max(1,min(60,(int)ceil($deadline-microtime(true)))),true);
    }
    if($state!=='completed')throw new RuntimeException('SD.cpp '.$state.': '.(string)($job['error']['message']??'No video produced.'));
    $result=$job['result']??[];[$bytes,$ext,$mime]=llc_sdcpp_video_result($result);
    $fps=$result['fps']??null;$frames=$result['frame_count']??null;unset($result,$job);
    $file=$store($db,$uid,$bytes,$ext,$mime);unset($bytes);
    $meta=['provider'=>'sdcpp','job_id'=>$id,'mode'=>$mode,'fps'=>$fps,'frames'=>$frames,'duration'=>is_numeric($fps)&&$fps>0&&is_numeric($frames)?$frames/$fps:null];
    llc_sse_send(['type'=>'attachment','attachment'=>['id'=>'att_'.bin2hex(random_bytes(5)),'type'=>'video','generated'=>true,'model'=>'sdcpp','meta'=>$meta]+$file]);
    $submissionUncertain=false;
    return ['ok'=>true,'provider'=>'sdcpp','job_id'=>$id,'count'=>1,'attachments'=>[$file],'note'=>'Video attached. Do not generate another video unless requested.'];
  }catch(Throwable $e){
    $err=$e->getMessage();if($cfg['api_key']!=='')$err=str_replace($cfg['api_key'],'[redacted]',$err);
    return ['ok'=>false,'provider'=>'sdcpp','job_id'=>$id,'cancelled'=>str_contains(strtolower($err),'cancelled'),'error'=>substr($err,0,1200).($submissionUncertain?' Do not automatically resubmit.':'')];
  }finally{
    if($active&&$id!==''){try{$request($cfg,'/jobs/'.rawurlencode($id).'/cancel',[],10);}catch(Throwable $ignored){}}
    ignore_user_abort((bool)$previousAbort);
  }
}
