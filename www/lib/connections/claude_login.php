<?php
declare(strict_types=1);

// Keep authentication in the official CLI. The web UI only relays its login
// URL and (if needed) the one-time authorization code to the same process.
function llc_claude_path_key(string $p): string {
  $p=rtrim(str_replace('\\','/',$p),'/');
  return PHP_OS_FAMILY==='Windows'?strtolower($p):$p;
}
function llc_claude_inside(string $p,string $root): bool {
  $p=llc_claude_path_key($p); $root=llc_claude_path_key($root);
  return $p===$root || str_starts_with($p,$root.'/');
}
function llc_claude_profile_candidate(string $app,string $web,string $dbFile,string $override=''): string {
  if ($override!=='') return $override;
  $data=realpath(dirname($dbFile));
  // Respect an explicitly external LLC data directory; otherwise keep the
  // profile in the normal installation-relative data/claude folder.
  if ($data!==false && !llc_claude_inside(dirname($dbFile),$app) && !llc_claude_inside($data,$web) && !llc_claude_inside($data,$app) && $data!==realpath($app.'/data')) {
    return $data.DIRECTORY_SEPARATOR.'claude';
  }
  return $app.DIRECTORY_SEPARATOR.'data'.DIRECTORY_SEPARATOR.'claude';
}
function llc_claude_profile_paths(): array {
  $app=realpath(__DIR__.'/../..');
  if ($app===false) throw new RuntimeException('Cannot determine LLC installation directory.');
  $web=realpath((string)($_SERVER['DOCUMENT_ROOT']??''));
  if ($web===false || empty($_SERVER['DOCUMENT_ROOT'])) $web=$app;
  $override=defined('LLC_CLAUDE_CONFIG_DIR')?(string)LLC_CLAUDE_CONFIG_DIR:(string)(getenv('CLAUDE_CONFIG_DIR')?:'');
  $db=function_exists('llc_db_path')?llc_db_path():$app.'/data/locallightchat.sqlite';
  $candidate=llc_claude_profile_candidate($app,$web,$db,$override);
  if (!llc_claude_absolute($candidate)) throw new RuntimeException('Claude profile path must be absolute.');
  $parent=realpath(dirname($candidate));
  if ($parent===false && $override==='' && llc_claude_path_key(dirname($candidate))===llc_claude_path_key($app.'/data')) {
    @mkdir($app.'/data',0775); $parent=realpath($app.'/data');
  }
  if ($parent===false) throw new RuntimeException('Claude profile parent directory does not exist: '.dirname($candidate));
  $path=$parent.DIRECTORY_SEPARATOR.basename($candidate);
  if (in_array(basename($candidate),['.','..',''],true) || llc_claude_inside($web,$path) || llc_claude_inside($app,$path)) throw new RuntimeException('Invalid Claude profile directory.');
  // Keep the profile dedicated to Claude; a custom deployment may host
  // the data directory differently. No HTTP reachability checks are made.
  if (llc_claude_inside($candidate,$app) && !llc_claude_inside($candidate,$app.'/data')) throw new RuntimeException('An in-app Claude profile must be a dedicated subdirectory of data.');
  if (llc_claude_path_key($candidate)===llc_claude_path_key($app.'/data') || llc_claude_path_key($path)===llc_claude_path_key((string)realpath($app.'/data'))) throw new RuntimeException('Claude needs its own subdirectory of data.');
  return ['path'=>$path];
}
function llc_claude_profile_location(): string { return llc_claude_profile_paths()['path']; }
// Install default static-file deny rules, without modifying an operator's
// existing rules or requiring any particular web server configuration.
function llc_claude_profile_protect(string $dir): void {
  $rules=[
    '.htaccess'=>"# LocalLightChat private Claude profile\n<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n",
    'web.config'=>"<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><security><authorization><clear/><add accessType=\"Deny\" users=\"*\" /></authorization></security></system.webServer></configuration>\n"
  ];
  foreach ($rules as $name=>$content) {
    $file=$dir.'/'.$name;
    if (is_file($file) || is_link($file)) continue;
    $h=@fopen($file,'x');
    if (!$h) { if (!is_file($file)) llc_claude_debug('profile_protection_warning',['file'=>$name]); continue; }
    try { if (@fwrite($h,$content)!==strlen($content)) llc_claude_debug('profile_protection_warning',['file'=>$name]); }
    finally { fclose($h); }
    @chmod($file,0644);
  }
}
// Windows mkdir(0700) does not set an ACL. Harden newly created directories
// with Windows' own account/ACL tools, before the CLI can store credentials.
// Existing operator-provided directories must already have private ACLs.
function llc_claude_windows_protect_new_dir(string $path): void {
  $system=rtrim((string)(getenv('SystemRoot')?:getenv('WINDIR')),'/\\').DIRECTORY_SEPARATOR.'System32';
  $run=static function(array $cmd): string {
    $p=@proc_open($cmd,[0=>['file','NUL','r'],1=>['pipe','w'],2=>['file','NUL','w']],$pipes,null,null,['bypass_shell'=>true]);
    if (!is_resource($p)) throw new RuntimeException('Cannot initialize private Windows Claude profile ACL.');
    $out=stream_get_contents($pipes[1]);fclose($pipes[1]);
    if (proc_close($p)!==0 || $out===false) throw new RuntimeException('Cannot initialize private Windows Claude profile ACL. Use a private NTFS directory.');
    return $out;
  };
  if (!llc_claude_absolute($system)) throw new RuntimeException('Cannot locate Windows ACL utilities. Configure a private NTFS profile directory.');
  $who=$run([$system.'\\whoami.exe','/user','/fo','csv','/nh']);
  if (!preg_match('/\bS-1-[0-9]+(?:-[0-9]+)+\b/',$who,$m)) throw new RuntimeException('Cannot determine Windows service account SID.');
  $run([$system.'\\icacls.exe',$path,'/grant:r','*'.$m[0].':(OI)(CI)F','/inheritance:r']);
}
function llc_claude_profile_dir(): string {
  $paths=llc_claude_profile_paths(); $path=$paths['path'];
  if (is_link($path)) throw new RuntimeException('Claude profile must not be a symbolic link.');
  if (!is_dir($path)) {
    $created=@mkdir($path,0700);
    if (!$created && !is_dir($path)) {
      llc_claude_debug('profile_error',['path'=>$path,'reason'=>'mkdir_failed']);
      throw new RuntimeException('Cannot create private Claude profile: '.$path.'. Create this directory for the PHP service account, or configure an external LLC data directory.');
    }
    if ($created && PHP_OS_FAMILY==='Windows') {
      try {llc_claude_windows_protect_new_dir($path);} catch (Throwable $e) {llc_claude_debug('profile_protection_warning',['reason'=>'windows_acl']);}
    }
  }
  clearstatcache(true,$path);
  if (is_link($path) || !is_dir($path) || llc_claude_path_key((string)realpath($path))!==llc_claude_path_key($path)) throw new RuntimeException('Claude profile path is not a regular directory.');
  if (!is_writable($path) || !is_readable($path)) throw new RuntimeException('Claude profile is not writable by the PHP service account: '.$path);
  if (PHP_OS_FAMILY!=='Windows' && (fileperms($path)&077)!==0) {
    // Existing portable installations may have been extracted with broader
    // permissions. Best effort only; hosting policy belongs to the operator.
    if (!@chmod($path,0700)) llc_claude_debug('profile_protection_warning',['reason'=>'directory_mode']);
  }
  llc_claude_profile_protect($path);
  return $path;
}
function llc_claude_login_url(string $raw): ?string {
  // Only surface HTTPS OAuth authorization links from the official CLI, not
  // arbitrary URLs or its raw output. No authorization URL is ever logged.
  $raw=preg_replace('/\x1b\[[0-?]*[ -\/]*[@-~]/','',$raw)??'';
  if (!preg_match_all('~https://[^\s<>"\x00-\x1f]+~i',$raw,$matches)) return null;
  foreach ($matches[0] as $url) {
    $url=rtrim($url,').,;'); $p=parse_url($url);
    if (!is_array($p) || isset($p['user']) || isset($p['pass']) || isset($p['port']) || !in_array(strtolower($p['host']??''),['claude.ai','claude.com','www.claude.com','platform.claude.com','console.anthropic.com','claude.ai','auth.claude.com','auth.anthropic.com'],true)) continue;
    if (!preg_match('~/(?:oauth|auth)/.*authorize(?:/|$)~i',$p['path']??'') && !str_ends_with($p['path']??'','/authorize')) continue;
    if (strlen($url)>16384) continue;
    return $url;
  }
  return null;
}
function llc_claude_login_code_valid(string $code): bool {
  return strlen($code)>0 && strlen($code)<=4096 && !preg_match('/[\x00-\x20\x7f]/',$code);
}
function llc_claude_login_relay(string $uid,string $id,string $code): void {
  if (!preg_match('/\A[a-f0-9]{32}\z/D',$id) || !llc_claude_login_code_valid($code)) throw new RuntimeException('Invalid login code or expired login session.');
  $profile=llc_claude_profile_dir();
  $metaPath=$profile.'/.llc-login-'.$id.'.json';
  if (is_link($metaPath) || !is_file($metaPath)) throw new RuntimeException('Login is no longer active. Start again.');
  $meta=json_decode((string)@file_get_contents($metaPath),true);
  if (!is_array($meta) || ($meta['uid']??null)!==$uid || ($meta['expires']??0)<time() || !preg_match('/\A127\.0\.0\.1:[0-9]{1,5}\z/D',(string)($meta['address']??'')) || !preg_match('/\A[a-f0-9]{64}\z/D',(string)($meta['secret']??''))) throw new RuntimeException('Login is no longer active. Start again.');
  $socket=@stream_socket_client('tcp://'.$meta['address'],$errno,$error,2);
  if (!$socket) throw new RuntimeException('Login process is no longer available. Start again.');
  try {
    stream_set_timeout($socket,2);
    $packet=llc_claude_json(['secret'=>$meta['secret'],'code'=>$code])."\n";
    if (@fwrite($socket,$packet)!==strlen($packet)) throw new RuntimeException('Could not send code to Claude CLI.');
    if (trim((string)@fgets($socket,32))!=='ok') throw new RuntimeException('Claude CLI did not accept the code.');
  } finally { fclose($socket); }
}
function llc_claude_login_run(string $uid,callable $emit,callable $cancelled,float $timeout=180): void {
  $profile=llc_claude_profile_dir(); $exe=llc_claude_executable(); $env=llc_claude_env();
  $env['PATH']=implode(PATH_SEPARATOR,array_unique(array_filter(array_merge(explode(PATH_SEPARATOR,(string)($env['PATH']??'')),[dirname($exe)],PHP_OS_FAMILY==='Windows'?[]:['/usr/local/bin','/usr/bin','/bin']),'llc_claude_absolute')));
  $lockPath=$profile.'/.llc-login.lock';
  if (is_link($lockPath)) throw new RuntimeException('Invalid Claude login lock.');
  $lock=@fopen($lockPath,'c');
  if (!$lock) throw new RuntimeException('Cannot open Claude login lock.');
  @chmod($lockPath,0600);
  if (!flock($lock,LOCK_EX|LOCK_NB)) {fclose($lock);throw new RuntimeException('A Claude login is already running.');}
  $id=bin2hex(random_bytes(16)); $secret=bin2hex(random_bytes(32));
  $dir=$profile.'/.llc-login-'.$id; $metaPath=$dir.'.json';
  $proc=null;$server=null;$pipes=[];$handles=[];$paths=[];$url=null;$sentCode=false;$exit=-1;$tail=['',''];
  try {
    if (!@mkdir($dir,0700)) throw new RuntimeException('Cannot create private Claude login working directory.');
    foreach (['stdout','stderr'] as $name) {
      $path=$dir.'/'.$name; $paths[]=$path;
      if (@file_put_contents($path,'')===false) throw new RuntimeException('Cannot prepare Claude login output.');
      @chmod($path,0600);
      $h=@fopen($path,'rb'); if (!$h) throw new RuntimeException('Cannot read Claude login output.'); $handles[]=$h;
    }
    if (function_exists('stream_socket_server') && function_exists('stream_socket_client')) {
      $server=@stream_socket_server('tcp://127.0.0.1:0',$errno,$error);
      if (is_resource($server)) {
        $meta=['uid'=>$uid,'address'=>stream_socket_get_name($server,false),'secret'=>$secret,'expires'=>time()+(int)ceil($timeout)+5];
        if (@file_put_contents($metaPath,llc_claude_json($meta),LOCK_EX)===false) throw new RuntimeException('Cannot initialize Claude login relay.');
        @chmod($metaPath,0600);
      }
    }
    $proc=@proc_open([$exe,'auth','login'],[0=>['pipe','r'],1=>['file',$paths[0],'w'],2=>['file',$paths[1],'w']],$pipes,$dir,$env,['bypass_shell'=>true]);
    if (!is_resource($proc)) throw new RuntimeException('Could not launch Claude auth login.');
    llc_claude_debug('login_start',['profile'=>$profile,'relay'=>is_resource($server)]);
    $emit(['type'=>'status','message'=>'Waiting for Claude Code login URL…']);
    $started=microtime(true); $lastPing=$started;
    $read=function(bool $final=false) use (&$tail,$handles,&$url,$emit,$id,$server): void {
      foreach ($handles as $i=>$h) {
        fseek($h,ftell($h));
        $chunk=fread($h,65536); if ($chunk!==false && $chunk!=='') $tail[$i]=substr($tail[$i].$chunk,-32768);
        // Wait for a delimiter; otherwise a split URL might be emitted truncated.
        if ($url===null && preg_match('~https://[^\s<>"\x00-\x1f]+(?=[\s<>"\x00-\x1f])~i',$tail[$i],$m)) {
          $found=llc_claude_login_url($tail[$i]);
          if ($found!==null && (str_contains($tail[$i],$found."\n")||str_contains($tail[$i],$found."\r")||preg_match('~'.preg_quote($found,'~').'[\s<>"\x00-\x1f]~',$tail[$i]))) {
            $url=$found;$emit(['type'=>'ready','url'=>$url,'login_id'=>$id,'code_supported'=>is_resource($server)]);
          }
        } elseif ($url===null && $final && ($found=llc_claude_login_url($tail[$i]))!==null) {
          $url=$found;$emit(['type'=>'ready','url'=>$url,'login_id'=>$id,'code_supported'=>is_resource($server)]);
        }
      }
    };
    while (true) {
      $read(); $status=proc_get_status($proc);
      if (!$status['running']) {$exit=(int)$status['exitcode'];$read(true);break;}
      if ($cancelled()) throw new RuntimeException('Claude login cancelled.');
      if (microtime(true)-$started>$timeout) throw new RuntimeException('Claude login timed out. Start again, or use the terminal fallback.');
      if (is_resource($server) && !$sentCode && $url!==null && ($peer=@stream_socket_accept($server,0))) {
        try {
          stream_set_timeout($peer,1); $line=@fgets($peer,8192); $packet=is_string($line)?json_decode($line,true):null;
          if (is_array($packet) && is_string($packet['secret']??null) && hash_equals($secret,$packet['secret']) && is_string($packet['code']??null) && llc_claude_login_code_valid($packet['code'])) {
            $code=$packet['code']."\n";
            if (@fwrite($pipes[0],$code)===strlen($code)) {fflush($pipes[0]);$sentCode=true;@fwrite($peer,"ok\n");$emit(['type'=>'status','message'=>'Code sent to Claude Code. Waiting for sign-in…']);}
          }
        } finally {fclose($peer);unset($packet,$line,$code);}
      }
      if (microtime(true)-$lastPing>=1) {$emit(['type'=>'ping']);$lastPing=microtime(true);}
      foreach ($paths as $path) {clearstatcache(true,$path);if (filesize($path)>1024*1024) throw new RuntimeException('Claude login output exceeded limit.');}
      usleep(30000);
    }
    $close=proc_close($proc);$proc=null;$exit=$exit>=0?$exit:$close;
    llc_claude_debug('login_exit',['exit'=>$exit,'url_seen'=>$url!==null,'code_sent'=>$sentCode,'stderr_kind'=>llc_claude_stderr_kind($tail[1])]);
    if ($exit!==0) throw new RuntimeException('Claude auth login failed (exit '.$exit.'). Use the terminal fallback if this CLI requires an interactive terminal.');
    $auth=llc_claude_capture(['auth','status']); $j=json_decode($auth['text'],true);
    if (isset($j['configDirectory']) && llc_claude_path_key((string)$j['configDirectory'])!==llc_claude_path_key($profile)) throw new RuntimeException('Claude reports a different configuration directory. Check its managed settings.');
    if ($auth['exit']!==0 || !is_array($j) || ($j['loggedIn']??false)!==true) throw new RuntimeException('Claude login ended but authentication is not active. Use the terminal fallback.');
    $emit(['type'=>'done']);
  } finally {
    if (is_resource($proc)) { @proc_terminate($proc);usleep(100000);if (proc_get_status($proc)['running']) @proc_terminate($proc,9); }
    foreach ($pipes as $p) if (is_resource($p)) fclose($p);
    if (is_resource($proc)) @proc_close($proc);
    if (is_resource($server)) fclose($server);
    foreach ($handles as $h) fclose($h);
    @unlink($metaPath);foreach ($paths as $path) @unlink($path);@rmdir($dir);
    flock($lock,LOCK_UN);fclose($lock);
  }
}
