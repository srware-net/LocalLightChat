<?php
declare(strict_types=1);
require_once __DIR__ . '/SdCppVideo.php';
require_once __DIR__ . '/OpenRouterCatalogTransport.php';

// OpenRouter's job API is separate from its synchronous image API.
function llc_or_video_key_name(string $mode): string { return $mode==='i2v'?'video_i2v_openrouter_config':'video_openrouter_config'; }
function llc_or_video_normalize(array $raw): array {
  $provider=$raw['provider']??'comfyui';
  if (!in_array($provider,['comfyui','openrouter','sdcpp'],true)) throw new RuntimeException('Invalid video provider.');
  $c=['provider'=>$provider,'api_key'=>trim((string)($raw['api_key']??'')),'model'=>trim((string)($raw['model']??'')), 'timeout'=>(int)($raw['timeout']??1800),'frame_mode'=>$raw['frame_mode']??'first'];
  if (strlen($c['api_key'])>512 || preg_match('/[\r\n]/',$c['api_key']) || strlen($c['model'])>200 || ($c['model']!==''&&!preg_match('~^[a-zA-Z0-9._:/-]+$~D',$c['model']))) throw new RuntimeException('Invalid API key or model.');
  if ($c['api_key']==='********') throw new RuntimeException('Invalid API key.');
  if ($c['timeout']<30||$c['timeout']>3600||!in_array($c['frame_mode'],['first','both'],true)) throw new RuntimeException('Invalid video timeout or frame mode.');
  foreach (['duration','seed','resolution','aspect_ratio','size','generate_audio'] as $k) {
    $v=$raw[$k]??null;if ($v===null||$v==='') continue;
    if (in_array($k,['duration','seed'],true)) {
      if (!is_int($v)||($k==='duration'&&($v<1||$v>3600))||($k==='seed'&&$v<0)) throw new RuntimeException('Invalid video '.$k.'.');
    } elseif ($k==='generate_audio') { if (!is_bool($v)) throw new RuntimeException('Invalid audio setting.'); }
    elseif (!is_string($v)||!preg_match('~^[a-zA-Z0-9:x]+$~D',$v)||strlen($v)>32) throw new RuntimeException('Invalid video '.$k.'.');
    $c[$k]=$v;
  }
  if (isset($c['size'])&&(isset($c['resolution'])||isset($c['aspect_ratio']))) throw new RuntimeException('Choose size or resolution/aspect ratio, not both.');
  // Legacy settings key also stores the selected video provider. Keep independent SD.cpp defaults here.
  $c['sdcpp']=llc_sdcpp_video_normalize(is_array($raw['sdcpp']??null)?$raw['sdcpp']:[]);
  return $c;
}
function llc_or_video_raw_config(PDO $db,array $u,string $mode): array {
  $raw=json_decode((string)llc_image_cfg_get($db,$u,llc_or_video_key_name($mode)),true);
  try {return llc_or_video_normalize(is_array($raw)?$raw:[]);} catch(Throwable $e){return llc_or_video_normalize([]);}
}
function llc_or_video_shared_key(PDO $db,array $u): string {
  // Missing is different from explicitly cleared. Import legacy video keys only
  // until the user saves the dedicated shared setting for the first time.
  $stored=llc_image_cfg_get($db,$u,'video_openrouter_api_key');
  if ($stored!==null) return trim($stored);
  foreach (['t2v','i2v'] as $mode) {
    $key=llc_or_video_raw_config($db,$u,$mode)['api_key'];
    if ($key!=='') return $key;
  }
  return '';
}
function llc_or_video_config(PDO $db,array $u,string $mode): array {
  $c=llc_or_video_raw_config($db,$u,$mode);
  $c['api_key']=llc_or_video_shared_key($db,$u);
  return $c;
}
function llc_or_video_key(PDO $db,array $u,array $cfg): string {
  return llc_or_video_shared_key($db,$u);
}
function llc_or_video_public_config(PDO $db,array $u,string $mode): array {
  $c=llc_or_video_config($db,$u,$mode);$key=llc_or_video_key($db,$u,$c);
  $c['key_configured']=$key!==''&&$key!=='********';
  if (llc_inherit_global_image($db,$u)) { if($c['api_key']!=='') $c['api_key']='********'; if($c['sdcpp']['api_key']!=='') $c['sdcpp']['api_key']='********'; }
  return $c;
}
function llc_or_video_ready(PDO $db,array $u,string $mode): bool {
  $c=llc_or_video_config($db,$u,$mode);$key=llc_or_video_key($db,$u,$c);
  return $c['provider']==='openrouter'&&$c['model']!==''&&$key!==''&&$key!=='********';
}
function llc_or_video_url(string $url,string $id,bool $content=false): string {
  if (!preg_match('/^[a-zA-Z0-9_-]{1,200}$/D',$id)) throw new RuntimeException('Invalid OpenRouter job ID.');
  if (str_starts_with($url,'/api/v1/videos/')) $url='https://openrouter.ai'.$url;
  $p=parse_url($url);$host=strtolower((string)($p['host']??''));
  if (!$p||($p['scheme']??'')!=='https'||!($host==='openrouter.ai'||str_ends_with($host,'.openrouter.ai'))||isset($p['user'])||isset($p['pass'])||isset($p['fragment'])||isset($p['port'])&&$p['port']!==443||($p['path']??'')!=='/api/v1/videos/'.$id.($content?'/content':'')) throw new RuntimeException('Unexpected OpenRouter video URL.');
  return $url;
}
function llc_or_video_json(string $url,string $key,?array $body=null,int $timeout=40): array {
  $headers=['Accept: application/json','Authorization: Bearer '.$key,'X-OpenRouter-Title: PrivateWebChat'];
  $ch=curl_init($url);$opts=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>max(1,$timeout)];
  if ($body!==null){$headers[]='Content-Type: application/json';$opts[CURLOPT_POST]=true;$opts[CURLOPT_POSTFIELDS]=json_encode($body,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);}
  $opts[CURLOPT_HTTPHEADER]=$headers;curl_setopt_array($ch,$opts);
  try {$raw=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);$err=curl_error($ch);}finally{curl_close($ch);}
  $j=is_string($raw)?json_decode($raw,true):null;
  if ($status<200||$status>=300||!is_array($j)||isset($j['error'])&&!isset($j['status'])) {
    $msg=$j['error']??$err?:'Invalid response';if(is_array($msg))$msg=$msg['message']??'API error';
    $msg=is_string($msg)?substr($key!==''?str_replace($key,'[redacted]',$msg):$msg,0,1000):'API error';
    throw new RuntimeException('OpenRouter video HTTP '.$status.': '.$msg,$status);
  }
  return $j;
}
// Models V2 uses typed modality descriptors; older catalogs use strings and
// flat capability fields. Normalize once for both the settings and job paths.
function llc_or_video_modality_types($modalities): array {
  $types=[];
  if (is_array($modalities)) foreach ($modalities as $entry) {
    $type=is_array($entry)?($entry['type']??null):$entry;
    if (is_string($type)&&$type!=='') $types[]=$type;
  }
  return array_values(array_unique($types));
}
function llc_or_video_catalog_model(array $m): ?array {
  if (!is_string($m['id']??null)||$m['id']===''||!empty($m['upscale_factor'])||!empty($m['creativity'])||preg_match('~(?:^|[/_-])upscal(?:e|er|ing)(?:$|[/_-])~i',$m['id'])) return null;
  $outputTypes=llc_or_video_modality_types($m['output_modalities']??null) ?: llc_or_video_modality_types($m['architecture']['output_modalities']??null);
  if ($outputTypes&&!in_array('video',$outputTypes,true)) return null;
  $params=[];
  foreach ((array)($m['output_modalities']??[]) as $entry) {
    if (is_array($entry)&&($entry['type']??null)==='video'&&is_array($entry['supported_parameters']??null)) {
      $params=$entry['supported_parameters'];break;
    }
  }
  // Upscale-only models must not appear in the generation lists.
  if (!empty($params['upscale_factor'])||!empty($params['creativity'])) return null;
  foreach (['duration'=>'supported_durations','resolution'=>'supported_resolutions','aspect_ratio'=>'supported_aspect_ratios','size'=>'supported_sizes'] as $key=>$field) {
    if (!isset($m[$field])&&is_array($params[$key]['values']??null)) $m[$field]=$params[$key]['values'];
  }
  if (!isset($m['seed'])&&($params['seed']['type']??null)==='integer') $m['seed']=true;
  // Do not infer frame support from image input alone: references and first/last
  // frames are distinct capabilities in the Video API.
  if (!isset($m['supported_frame_images'])) {
    $frames=[];
    foreach ((array)($m['input_modalities']??[]) as $entry) {
      if (!is_array($entry)||($entry['type']??null)!=='image') continue;
      foreach ((array)($entry['supported_inputs']['role']['values']??[]) as $role) {
        if (in_array($role,['first_frame','last_frame'],true)) $frames[]=$role;
      }
    }
    $m['supported_frame_images']=array_values(array_unique($frames));
  }
  $m['input_modalities']=llc_or_video_modality_types($m['input_modalities']??null) ?: llc_or_video_modality_types($m['architecture']['input_modalities']??null);
  return array_intersect_key($m,array_flip(['id','name','supported_durations','supported_resolutions','supported_aspect_ratios','supported_sizes','supported_frame_images','generate_audio','seed','pricing_skus','input_modalities']));
}
function llc_or_video_parse_catalog(array $j): array {
  if (!is_array($j['data']??null)||!array_is_list($j['data'])) throw new RuntimeException('Unexpected OpenRouter video model catalog response (missing data list).');
  $out=[];
  foreach ($j['data'] as $m) {
    if (is_array($m)&&($model=llc_or_video_catalog_model($m))!==null) $out[]=$model;
  }
  return $out;
}
function llc_or_video_catalog(string $key): array {
  return llc_or_video_parse_catalog(llc_or_catalog_load('https://openrouter.ai/api/v1/videos/models',$key,'/videos/models'));
}
function llc_or_video_model_allowed(array $m,string $mode): bool {
  if($mode==='i2v') return in_array('first_frame',(array)($m['supported_frame_images']??[]),true);
  $types=llc_or_video_modality_types($m['input_modalities']??null);
  return !$types||in_array('text',$types,true);
}
function llc_or_video_models_action(): void {
  $db=llc_db();$u=llc_require_user($db);$j=llc_read_json();$mode=($j['mode']??'')==='i2v'?'i2v':'t2v';
  header('Cache-Control: no-store, private');
  header('X-PWC-Catalog-Version: 119');
  $key='';
  try {
    $key=llc_or_video_key($db,$u,llc_or_video_config($db,$u,$mode));
    if(!$key||$key==='********')throw new RuntimeException('Enter an OpenRouter API key first.');
    $raw=llc_or_catalog_load('https://openrouter.ai/api/v1/videos/models',$key,'/videos/models');
    $catalog=llc_or_video_parse_catalog($raw);
    $models=array_values(array_filter($catalog,fn($m)=>llc_or_video_model_allowed($m,$mode)));
    if (!$models) throw new RuntimeException('OpenRouter /videos/models returned '.count($raw['data']).' upstream models; '.count($catalog).' passed the generation filter, 0 support '.$mode.'.');
    llc_json(['models'=>$models,'upstream_count'=>count($raw['data']),'generation_count'=>count($catalog),'catalog_version'=>119]);
  }catch(Throwable $e){llc_json(['error'=>llc_or_catalog_redact($e->getMessage(),$key),'catalog_version'=>119],502);}

}
function llc_or_video_payload(array $cfg,array $model,array $args,string $mode): array {
  $prompt=$args['prompt']??null;if(!is_string($prompt)||trim($prompt)==='')throw new RuntimeException('Missing video prompt.');
  $body=['model'=>$cfg['model'],'prompt'=>$prompt];
  $allowed=['duration','resolution','aspect_ratio','size','seed','generate_audio'];
  foreach($args as $k=>$v)if(!in_array($k,array_merge($allowed,['prompt','images']),true))throw new RuntimeException('Unsupported OpenRouter video parameter: '.$k);
  if($mode==='t2v'&&isset($args['images']))throw new RuntimeException('Use video_from_image for source images.');
  $values=array_intersect_key($cfg,array_flip($allowed));
  // An explicit choice of one sizing method overrides the saved other method.
  if(isset($args['size']))unset($values['resolution'],$values['aspect_ratio']);
  if(isset($args['resolution'])||isset($args['aspect_ratio']))unset($values['size']);
  foreach($allowed as $k)if(array_key_exists($k,$args))$values[$k]=$args[$k];
  if(($values['seed']??null)===-1)unset($values['seed']);
  $values=llc_or_video_normalize($values);
  foreach(['duration'=>'supported_durations','resolution'=>'supported_resolutions','aspect_ratio'=>'supported_aspect_ratios','size'=>'supported_sizes'] as $k=>$field)if(isset($values[$k])){
    if(!in_array($values[$k],(array)($model[$field]??[]),true))throw new RuntimeException('Unsupported '.$k.' for '.$cfg['model'].'. Supported: '.implode(', ',(array)($model[$field]??[])));
    $body[$k]=$values[$k];
  }
  if(isset($values['seed'])){if(($model['seed']??null)!==true)throw new RuntimeException('This model does not advertise seed support.');$body['seed']=$values['seed'];}
  if(isset($values['generate_audio']))$body['generate_audio']=$values['generate_audio']; // false in catalog is a default, not a capability denial
  if(!llc_or_video_model_allowed($model,$mode))throw new RuntimeException('Selected model does not support this video mode.');
  if($mode==='i2v'&&$cfg['frame_mode']==='both'&&!in_array('last_frame',(array)($model['supported_frame_images']??[]),true))throw new RuntimeException('Selected model does not support a last frame.');
  return $body;
}
function llc_or_video_frame(PDO $db,string $uid,array $a): string {
  $limit=min(llc_upload_hard_limit_bytes($db),10*1024*1024);
  if(is_string($a['data_url']??null)&&$a['data_url']!==''){
    $data=$a['data_url'];if(strlen($data)>4*(int)ceil($limit/3)+128||!preg_match('~^data:image/(?:png|jpeg|jpg|webp);base64,~i',$data))throw new RuntimeException('Video frames must be PNG, JPEG or WebP (max 10 MB per image).');
    $bin=base64_decode(substr($data,strpos($data,',')+1),true);
  }else{
    $row=null;$id=(string)($a['file_id']??'');
    if($id!=='')$row=llc_file_owned_row($db,$uid,$id);
    else {$path=parse_url((string)($a['url']??''),PHP_URL_PATH);if(is_string($path)&&str_contains($path,'/uploads/')){$st=$db->prepare('SELECT * FROM files WHERE user_id=? AND stored_name=? LIMIT 1');$st->execute([$uid,rawurldecode(basename($path))]);$row=$st->fetch(PDO::FETCH_ASSOC);}}
    if(!is_array($row))throw new RuntimeException('Source image is not an owned chat file.');
    $path=llc_file_path_from_row($row);$size=filesize($path);if(!$size||$size>$limit)throw new RuntimeException('Source image exceeds video upload limit (max 10 MB).');$bin=file_get_contents($path);
  }
  if(!is_string($bin)||strlen($bin)>$limit||!($info=@getimagesizefromstring($bin))||!in_array($info['mime']??'',['image/png','image/jpeg','image/webp'],true))throw new RuntimeException('Invalid video source image.');
  return 'data:'.$info['mime'].';base64,'.base64_encode($bin);
}
function llc_or_video_store(PDO $db,string $uid,string $url,string $key,int $timeout=300): array {
  $dir=llc_uploads_dir();if(!is_dir($dir)&&!@mkdir($dir,0755,true)&&!is_dir($dir))throw new RuntimeException('Cannot create uploads directory.');
  $id='f_'.bin2hex(random_bytes(8));$tmp=$dir.'/'.$id.'.part';$fp=fopen($tmp,'xb');if(!$fp)throw new RuntimeException('Cannot create temporary video.');
  $size=0;$path=null;$ch=null;
  try {
    $ch=curl_init($url);curl_setopt_array($ch,[CURLOPT_TIMEOUT=>max(1,$timeout),CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$key,'Accept: video/*, application/octet-stream'],CURLOPT_WRITEFUNCTION=>static function($ch,string $chunk)use($fp,&$size):int{if($size+strlen($chunk)>512*1024*1024)return 0;$n=fwrite($fp,$chunk);if($n===false)return 0;$size+=$n;return $n;}]);
    $ok=curl_exec($ch);$http=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);if($ok===false||$http!==200||$size<16)throw new RuntimeException('OpenRouter video download failed (HTTP '.$http.'). Maximum size: 512 MB.');
    fclose($fp);$fp=null;$head=file_get_contents($tmp,false,null,0,16);$ext=substr($head,4,4)==='ftyp'?'mp4':(substr($head,0,4)==="\x1a\x45\xdf\xa3"?'webm':'');if(!$ext)throw new RuntimeException('Invalid MP4/WebM output.');
    $mime='video/'.$ext;$stored=$id.'.'.$ext;$path=$dir.'/'.$stored;if(!rename($tmp,$path))throw new RuntimeException('Cannot save downloaded video.');
    $name='openrouter-video-'.gmdate('Ymd-His').'-'.substr($id,-6).'.'.$ext;
    $db->prepare('INSERT INTO files (id,user_id,original_name,stored_name,mime,size,created_at) VALUES (?,?,?,?,?,?,?)')->execute([$id,$uid,$name,$stored,$mime,$size,gmdate('c')]);
    return ['file_id'=>$id,'name'=>$name,'mime'=>$mime,'size'=>$size,'url'=>llc_base_url().'/uploads/'.rawurlencode($stored)];
  }catch(Throwable $e){if($path!==null)@unlink($path);throw $e;}finally{if(is_resource($fp))fclose($fp);if($ch!==null)curl_close($ch);@unlink($tmp);}
}
function llc_or_video_jobs_action(): void {
  $db=llc_db();$u=llc_require_user($db);
  $st=$db->prepare('SELECT id,mode,model,status,created_at FROM openrouter_video_jobs WHERE user_id=? ORDER BY created_at DESC LIMIT 20');$st->execute([$u['id']]);llc_json(['jobs'=>$st->fetchAll(PDO::FETCH_ASSOC)]);
}
function llc_or_video_run(PDO $db,string $uid,array $u,array $args,callable $status,string $mode,array $context=[],bool $resume=false,int $pollInterval=30): array {
  // These guards are request-local: never retry a potentially paid POST or an identical job in the same agent run.
  static $submissionUncertain=false,$submitted=[];
  $isRecovery=$resume;
  $id='';$lock=null;$previousAbort=null;
  try {
    @set_time_limit(0);$previousAbort=ignore_user_abort(true);
    if($resume){
      $id=(string)($args['job_id']??'');$st=$db->prepare('SELECT * FROM openrouter_video_jobs WHERE user_id=? AND id=?');$st->execute([$uid,$id]);$row=$st->fetch(PDO::FETCH_ASSOC);$st->closeCursor();if(!$row){$id='';throw new RuntimeException('No owned OpenRouter video job with this ID.');}
      $mode=$row['mode'];$cfg=llc_or_video_config($db,$u,$mode);$key=llc_or_video_key($db,$u,$cfg);if(!hash_equals($row['key_hash'],hash('sha256',$key)))throw new RuntimeException('Restore the original OpenRouter API key to retrieve this job.');
      $modelId=$row['model'];$poll=llc_or_video_url($row['poll_url'],$id);$job=['status'=>'pending'];
    }else{
      if($submissionUncertain)throw new RuntimeException('A video submission already failed or is unresolved in this turn. Do not retry; recover the existing job or check OpenRouter activity.');
      $cfg=llc_or_video_config($db,$u,$mode);$key=llc_or_video_key($db,$u,$cfg);if(!llc_or_video_ready($db,$u,$mode))throw new RuntimeException('Configure OpenRouter Video in Settings.');
      $status('OpenRouter · Checking model capabilities…');$model=null;
      foreach(llc_or_video_catalog($key) as $m)if($m['id']===$cfg['model']){$model=$m;break;}
      if(!$model)throw new RuntimeException('Selected video model is no longer available. Refresh the model list.');
      $body=llc_or_video_payload($cfg,$model,$args,$mode);$modelId=$cfg['model'];
      if($mode==='i2v'){
        $count=$cfg['frame_mode']==='both'?2:1;$refs=$args['images']??null;
        if(!is_array($refs)||!array_is_list($refs)||count($refs)!==$count)throw new RuntimeException('Provide exactly '.$count.' chat image reference(s), first then last.');
        foreach($refs as $ref)if(!is_string($ref)||!preg_match('/^img_m[1-9][0-9]*_[1-9][0-9]*$/D',$ref))throw new RuntimeException('Invalid chat image reference.');
        $images=\LLC\Media\ImageReferences::resolve($context,$refs);$body['frame_images']=[];
        foreach($images as $i=>$a)$body['frame_images'][]=['type'=>'image_url','image_url'=>['url'=>llc_or_video_frame($db,$uid,$a)],'frame_type'=>$i===0?'first_frame':'last_frame'];
      }
      if(connection_aborted())throw new RuntimeException('Chat disconnected before submission.');
      $status('OpenRouter · Submitting '.$modelId.'…');
      // Never retry POST: even a transport failure can mean a paid job was accepted.
      $fingerprint=hash('sha256',$uid.'|'.json_encode($body,JSON_THROW_ON_ERROR));
      if(isset($submitted[$fingerprint]))throw new RuntimeException('Identical video already submitted in this turn. Do not resubmit.');
      $submitted[$fingerprint]=true;$submissionUncertain=true;
      try{$job=llc_or_video_json('https://openrouter.ai/api/v1/videos',$key,$body,60);}catch(Throwable $e){throw new RuntimeException($e->getMessage().' Submission not retried; check OpenRouter activity before starting another job.');}
      unset($body);$id=(string)($job['id']??'');if(!preg_match('/^[a-zA-Z0-9_-]{1,200}$/D',$id)){$id='';throw new RuntimeException('OpenRouter returned no valid job ID; check your OpenRouter activity before retrying.');}
      $poll=llc_or_video_url((string)($job['polling_url']??('/api/v1/videos/'.$id)),$id);
      $db->prepare('INSERT INTO openrouter_video_jobs (user_id,id,mode,model,key_hash,poll_url,status,created_at,files_json) VALUES (?,?,?,?,?,?,?,?,?)')->execute([$uid,$id,$mode,$modelId,hash('sha256',$key),$poll,(string)($job['status']??'pending'),gmdate('c'),'[]']);
    }
    // One local worker per owned job; recovery cannot run concurrently with the original download.
    $lockPath=dirname(llc_db_path()).'/or-video-'.hash('sha256',$uid.'|'.$id).'.lock';$lock=fopen($lockPath,'c');if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))throw new RuntimeException('This job is already being retrieved.');
    $st=$db->prepare('SELECT files_json,status,output_count FROM openrouter_video_jobs WHERE user_id=? AND id=?');$st->execute([$uid,$id]);$saved=$st->fetch(PDO::FETCH_ASSOC);$st->closeCursor();$files=json_decode((string)($saved['files_json']??'[]'),true)?:[];
    if($isRecovery&&($saved['status']??'')==='completed'&&(int)($saved['output_count']??0)>0&&count($files)===(int)$saved['output_count']){
      $local=true;foreach($files as $file){$row=llc_file_owned_row($db,$uid,(string)($file['file_id']??''));try{if(!$row)throw new RuntimeException('Missing file');llc_file_path_from_row($row);}catch(Throwable $e){$local=false;break;}}
      if($local){foreach($files as $file)llc_sse_send(['type'=>'attachment','attachment'=>['id'=>'att_'.bin2hex(random_bytes(5)),'type'=>'video','generated'=>true,'model'=>$modelId,'meta'=>['provider'=>'openrouter','job_id'=>$id,'mode'=>$mode]]+$file]);return ['ok'=>true,'provider'=>'openrouter','job_id'=>$id,'count'=>count($files),'attachments'=>array_values($files),'note'=>'Previously saved video attached. No new generation submitted.'];}
    }
    $deadline=microtime(true)+$cfg['timeout'];$next=0;$last='';
    $status('OpenRouter · Job '.$id.' (stopping the chat does not cancel the remote job)');
    while(true){
      if(connection_aborted())throw new RuntimeException('Chat disconnected. The remote job may continue.');
      if(microtime(true)>=$deadline)throw new RuntimeException('Video wait timed out. Resume the existing job instead of generating again.');
      if($resume||$last!==''){
        try{$job=llc_or_video_json($poll,$key,null,min(30,max(1,(int)ceil($deadline-microtime(true)))));}
        catch(Throwable $e){if(!in_array($e->getCode(),[0,429,500,502,503,504],true))throw $e;$job=['status'=>'pending'];$status('OpenRouter · Temporary polling error; retrying status only.');}
      }
      $resume=false;if(isset($job['id'])&&(string)$job['id']!==$id)throw new RuntimeException('OpenRouter returned a different job ID.');$s=(string)($job['status']??'');
      if(!in_array($s,['pending','in_progress','completed','failed','cancelled','expired'],true))throw new RuntimeException('Unknown OpenRouter job status.');
      $db->prepare('UPDATE openrouter_video_jobs SET status=? WHERE user_id=? AND id=?')->execute([$s,$uid,$id]);
      if($s==='completed')break;
      if(in_array($s,['failed','cancelled','expired'],true))throw new RuntimeException('OpenRouter job '.$s.': '.substr(str_replace($key,'[redacted]',(string)($job['error']??'No further details')),0,1000));
      $last=$s;$status('OpenRouter · '.($s==='pending'?'Queued':'Generating video').' · '.$id);
      $next=min($deadline,microtime(true)+max(0,$pollInterval));
      while(microtime(true)<$next){usleep((int)(min(2,max(0,$next-microtime(true)))*1000000));llc_sse_send(['type'=>'ping']);if(connection_aborted())throw new RuntimeException('Chat disconnected. The remote job may continue.');}
    }
    $urls=$job['unsigned_urls']??[];if(!is_array($urls)||!count($urls))$urls=[preg_replace('~\?.*$~','',$poll).'/content?index=0'];
    if(count($urls)>16)throw new RuntimeException('Unexpected number of video outputs.');
    $db->prepare('UPDATE openrouter_video_jobs SET output_count=? WHERE user_id=? AND id=?')->execute([count($urls),$uid,$id]);
    $out=[];foreach(array_values($urls) as $i=>$url){
      if(connection_aborted())throw new RuntimeException('Chat disconnected. Resume this job to retrieve its result.');
      $file=$files[$i]??null;
      $row=is_array($file)?llc_file_owned_row($db,$uid,(string)($file['file_id']??'')):null;
      try{if(!$row)throw new RuntimeException('Missing file');llc_file_path_from_row($row);}catch(Throwable $e){$row=null;}
      if(!$row){
        $status('OpenRouter · Downloading video…');$file=llc_or_video_store($db,$uid,llc_or_video_url((string)$url,$id,true),$key,300);$files[$i]=$file;
        $db->prepare('UPDATE openrouter_video_jobs SET files_json=? WHERE user_id=? AND id=?')->execute([json_encode($files,JSON_THROW_ON_ERROR),$uid,$id]);
      }
      llc_sse_send(['type'=>'attachment','attachment'=>['id'=>'att_'.bin2hex(random_bytes(5)),'type'=>'video','generated'=>true,'model'=>$modelId,'meta'=>['provider'=>'openrouter','job_id'=>$id,'mode'=>$mode]]+$file]);$out[]=$file;
    }
    $cost=$job['usage']['cost']??null;$note='Video attached. Do not generate again unless explicitly requested.';
    if(is_numeric($cost))$status('OpenRouter · Completed · $'.(string)$cost);
    if(!$isRecovery)$submissionUncertain=false;
    return ['ok'=>true,'provider'=>'openrouter','job_id'=>$id,'cost'=>$cost,'count'=>count($out),'attachments'=>$out,'note'=>$note];
  }catch(Throwable $e){return ['ok'=>false,'provider'=>'openrouter','job_id'=>$id?:null,'error'=>$e->getMessage().($id?' Job ID: '.$id.'. Do not automatically resubmit; use video_resume if the user requests recovery.':'')];}
  finally{if(is_resource($lock)){flock($lock,LOCK_UN);fclose($lock);}if($previousAbort!==null)ignore_user_abort((bool)$previousAbort);}
}
